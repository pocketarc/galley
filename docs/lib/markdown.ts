import type { Doc } from "@/lib/source";

export function markdownUrl(page: Doc) {
  return `/markdown/${page.slugs.join("/") || "index"}.md`;
}

export async function markdown(page: Doc) {
  const { title, description, docType, audience, sources, getText } = page.data;
  const content = await getText("processed");
  const files = sources.map((path) => `- \`${path}\``).join("\n");
  return [
    `# ${title}`,
    description,
    `${docType} · For ${audience}`,
    content.trim(),
    ...(files ? ["## Implementation files", files] : []),
  ].join("\n\n");
}

export function textResponse(text: string) {
  return new Response(`${text}\n`, {
    headers: { "Content-Type": "text/markdown; charset=utf-8" },
  });
}
