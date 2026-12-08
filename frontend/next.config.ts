import type { NextConfig } from "next";
import createNextIntlPlugin from "next-intl/plugin";

const withNextIntl = createNextIntlPlugin("./src/i18n/request.ts");

const nextConfig: NextConfig = {
  output: "standalone",
  poweredByHeader: false,
  reactStrictMode: true,
  // Masque le logo « N » de Next.js qui s'anime à chaque navigation en
  // développement : il n'apporte rien aux utilisateurs et les intrigue.
  devIndicators: false,
};

export default withNextIntl(nextConfig);
