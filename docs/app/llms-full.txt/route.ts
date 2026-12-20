import { markdown, textResponse } from "@/lib/markdown";
import { source } from "@/lib/source";

export const dynamic = "force-static";

export async function GET() {
  const pages = await Promise.all(source.getPages().map(markdown));
  return textResponse(pages.join("\n\n---\n\n"));
}
