import { createMDX } from "fumadocs-mdx/next";

const withMDX = createMDX();

export default withMDX({
  agentRules: false,
  output: "export",
  trailingSlash: true,
  poweredByHeader: false,
  images: { unoptimized: true },
});
