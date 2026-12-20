import {
  defineConfig,
  defineDocs,
  frontmatterSchema,
} from "fumadocs-mdx/config";
import { fields } from "./lib/content-schema.mjs";

export const docs = defineDocs({
  dir: "content/docs",
  docs: {
    schema: frontmatterSchema.extend(fields),
    postprocess: {
      includeProcessedMarkdown: { output: "function", headingIds: false },
      extractLinkReferences: true,
    },
  },
});

export default defineConfig();
