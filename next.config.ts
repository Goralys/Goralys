import type { NextConfig } from "next";

const isDev = process.env.NODE_ENV === "development";
const csp = [
    "default-src 'self'",
    `script-src 'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ""}`,
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:",
    "font-src 'self' data:",
    `connect-src 'self' ${process.env.NEXT_PUBLIC_API_DOMAIN}`,
    "frame-ancestors 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "object-src 'none'",
].join("; ");

const nextConfig: NextConfig = {
    reactStrictMode: false,
    experimental: {
        cpus: 1,
    },
    poweredByHeader: false,
    allowedDevOrigins: ["0492554k.goralys.test"],
    headers: async () => {
        return [
            {
                source: "/:path*",
                headers: [
                    { key: "Content-Security-Policy-Report-Only", value: csp },
                    { key: "Strict-Transport-Security", value: "max-age=86400" },
                    { key: "X-Content-Type-Options", value: "nosniff" },
                    { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
                    { key: "X-Frame-Options", value: "DENY" },
                    { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
                ],
            },
        ];
    },
};

export default nextConfig;
