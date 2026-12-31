mod font;
mod input;
mod slots;
pub mod types;
mod utils;

use crate::font::{Font, append_marianne};
use crate::input::parse_input;
use crate::slots::{Kind, add_slot_ops, compute_slots_pos, parse_p_slots, parse_slots};
use crate::types::GResult;
use base64::{Engine as _, engine::general_purpose};
use chrono::Datelike;
use ironpress::{HtmlConverter, PageSize};
use lopdf::content::{Content, Operation};
use lopdf::Document;
use rayon::prelude::*;
use std::fs;
use std::fs::File;
use std::sync::Arc;
use zip::CompressionMethod::Stored;

fn load_image_as_data_uri(path: &str) -> GResult<String> {
    let data = fs::read(path)?;
    let b64 = general_purpose::STANDARD.encode(&data);
    Ok(format!("data:image/jpeg;base64,{}", b64))
}

fn load_font_as_data_uri(path: &str, mime_type: &str) -> GResult<String> {
    let data = fs::read(path)?;
    let b64 = general_purpose::STANDARD.encode(&data);
    Ok(format!("data:{};base64,{}", mime_type, b64))
}

fn inject_fonts_in_css(
    template_dir: &String,
    base_font: &String,
    mut css: String,
) -> GResult<String> {
    let dir = template_dir.to_owned();
    // Replace URLs in CSS
    for suffix in ["Regular", "Bold", "Italic", "BoldItalic"] {
        let file = format!("fonts/{base_font}-{suffix}.ttf");
        let uri = load_font_as_data_uri(format!("{dir}{file}").as_str(), "font/truetype")
            .map_err(|e| format!("{dir}{file}: {e}"))?;
        css = css.replace(&format!("url('{file}')"), &format!("url('{uri}')"));
    }

    Ok(css)
}

pub fn build_metadata(path: String) -> GResult<()> {
    let input_file: &str = path.as_str();
    let batch = Arc::new(parse_input(input_file)?);
    let template_dir = batch.template_dir.clone();
    let base_font = batch.base_font.clone();
    let pdfium_path = format!("{template_dir}{}", batch.pdfium.clone());

    // Read CSS
    let css = fs::read_to_string(template_dir.clone() + "style.css").map_err(|e| {
        format!(
            "CSS not found: {}, searched at {}",
            e,
            template_dir.clone() + "style.css"
        )
    })?;

    // Read HTML template
    let mut template = fs::read_to_string(template_dir.clone() + "main.html")
        .map_err(|e| format!("HTML template not found: {}", e))?;

    // Convert image to data URI
    let logo_file = format!("{template_dir}assets/{}", batch.logo_file.clone());
    match load_image_as_data_uri(logo_file.as_str()) {
        Ok(logo_uri) => {
            template = template.replace(
                &format!(r#"src="./assets/{}""#, batch.logo_file.clone()),
                &format!(r#"src="{}""#, logo_uri),
            );
        }
        Err(e) => {
            eprintln!(
                "Image not found at {} ({}), continuing without it",
                logo_file, e
            );
        }
    }

    // Inject fonts into CSS
    let css_with_fonts = match inject_fonts_in_css(&template_dir, &base_font, css) {
        Ok(css) => css,
        Err(e) => {
            eprintln!("Cannot load fonts ({}), using system fonts as fallback", e);
            fs::read_to_string(template_dir.clone() + "style-default.css")?
        }
    };

    template = template.replacen(
        "</head>",
        &format!("<style>\n{css_with_fonts}\n</style>\n</head>"),
        1,
    );

    // resolve current year
    template = template.replace("{year}", chrono::Local::now().year().to_string().as_str());

    let font_dir = template_dir.clone() + "fonts/";
    let converter = HtmlConverter::new()
        .add_font(
            base_font.as_str(),
            fs::read(format!("{font_dir}{base_font}-Regular.ttf"))?,
        )
        .add_font(
            format!("{base_font}-Bold").as_str(),
            fs::read(format!("{font_dir}{base_font}-Bold.ttf"))?,
        )
        .add_font(
            format!("{base_font}-Italic").as_str(),
            fs::read(format!("{font_dir}{base_font}-Italic.ttf"))?,
        )
        .add_font(
            format!("{base_font}-BoldItalic").as_str(),
            fs::read(format!("{font_dir}{base_font}-BoldItalic.ttf"))?,
        )
        .page_size(PageSize::A4);

    let file = File::create(format!("{template_dir}p_slots.json"))?;
    let slots = compute_slots_pos(&pdfium_path, &template, &converter, parse_slots(&template))?;
    serde_json::to_writer_pretty(file, &slots)?;

    let sentinel = converter.convert(&template)?;
    for s in slots {
        let needle = match &s.s.kind {
            Kind::Format => s.s.text,
            _ => format!("{{{}}}", s.s.name),
        };
        template = template.replace(needle.as_str(), "");
    }
    let empty: Vec<u8> = converter.convert(&template)?;

    fs::write(format!("{template_dir}sentinel.pdf"), sentinel)?; // optional but useful for debugging
    fs::write(format!("{template_dir}empty.pdf"), empty)?;

    Ok(())
}

pub fn render_overlay(path: String) -> GResult<()> {
    let input_file: &str = path.as_str();
    let batch = parse_input(input_file)?;
    let template_dir = batch.template_dir.clone();
    let base_font = batch.base_font.clone();

    let slots_path = format!("{template_dir}p_slots.json");
    let p_slots = parse_p_slots(slots_path.as_str())?;

    let mut doc = Document::load(format!("{template_dir}empty.pdf"))?;
    let pages = doc.get_pages();
    let page_id = pages.get(&1).expect("Invalid pdf, no first page");

    let (font, font_bold, font_italic) =
        append_marianne(page_id, &mut doc, template_dir, &base_font)?;

    let doc = Arc::new(doc);
    let batch = Arc::new(batch);

    let pool = rayon::ThreadPoolBuilder::new()
        .num_threads(batch.max_threads)
        .build()
        .map_err(|e| e.to_string())?;

    let base_name = base_font.as_str();
    let italic_name = format!("{base_font}-Italic");
    let italic_name = italic_name.as_str();
    let bold_name = format!("{base_font}-Bold");
    let bold_name = bold_name.as_str();
    
    let file = File::create(batch.out.clone())?;
    let (tx, rx) = std::sync::mpsc::sync_channel::<(&str, Vec<u8>)>(32);
    
    std::thread::scope(|s| -> Result<(), String> {
        let writer = s.spawn(move || -> Result<(), String> {
            let mut zip = zip::ZipWriter::new(file);
            let opt = zip::write::SimpleFileOptions::default()
                .compression_method(Stored);
            for (name, pdf) in rx {
                zip.start_file(name, opt).map_err(|e| e.to_string())?;
                std::io::Write::write_all(&mut zip, &pdf).map_err(|e| e.to_string())?;
            }
            zip.finish().map_err(|e| e.to_string())?;
            Ok(())
        });
        
        let rendered = pool.install(|| {
            batch
                .jobs
                .par_iter()
                .try_for_each_with(tx, |tx, j| -> Result<(), String> {
                    let mut doc = (*doc).clone();
                    let mut vars = j.vars.clone();
                    vars.insert(
                        "nom-complet".to_string(),
                        format!("{} {}", vars["nom"], vars["prénom"]),
                    );

                    let mut ops = vec![Operation::new("q", vec![])];
                    for slot in &p_slots {
                        let (font_name, face) = match slot.s.font {
                            Font::Bold => (bold_name, &font_bold),
                            Font::Italic => (italic_name, &font_italic),
                            _ => (base_name, &font),
                        };
                        add_slot_ops(&mut ops, slot, face, font_name, &vars, &j.flags)
                            .map_err(|e| e.to_string())?
                    }
                    ops.push(Operation::new("Q", vec![]));

                    let content = Content { operations: ops }
                        .encode()
                        .map_err(|e| e.to_string())?;
                    doc.add_page_contents(*page_id, content)
                        .map_err(|e| e.to_string())?;
                    
                    let mut pdf = Vec::new();
                    doc.save_to(&mut pdf).map_err(|e| e.to_string())?;
                    tx.send((j.output_file.as_str(), pdf))
                        .map_err(|e| e.to_string())
                })            
        });
            writer.join().map_err(|_| "writer panicked".to_string())??;
            rendered
    })?;

    Ok(())
}
