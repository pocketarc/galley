import { categories } from "@/lib/categories.mjs";
import { markdownUrl, textResponse } from "@/lib/markdown";
import { source } from "@/lib/source";

export const dynamic = "force-static";

export function GET() {
  const pages = source.getPages();
  const groups = [{ type: "overview", group: "Overview" }, ...categories];
  const index = groups.map(({ type, group }) => {
    const entries = pages
      .filter((page) => page.data.docType === type)
      .map(
        (page) =>
          `- [${page.data.title}](${markdownUrl(page)}): ${page.data.description}`,
      );
    return `## ${group}\n\n${entries.join("\n")}`;
  });
  return textResponse(
    ["# Galley", "[Galley documentation](/llms-full.txt)", ...index].join(
      "\n\n",
    ),
  );
}
