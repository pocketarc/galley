import { flattenTree } from "fumadocs-core/page-tree";
import { categories } from "@/lib/categories.mjs";
import { type Doc, source } from "@/lib/source";

function fromUrl(url: string) {
  return source.getPage(url.split(/[?#]/)[0].split("/").filter(Boolean));
}

export function footer(page: Doc) {
  if (page.data.docType !== "tutorial") return { enabled: false };
  const lessons = flattenTree(source.pageTree.children).filter(
    (item) => fromUrl(item.url)?.data.docType === "tutorial",
  );
  const index = lessons.findIndex((item) => item.url === page.url);
  return { items: { previous: lessons[index - 1], next: lessons[index + 1] } };
}

export function relatedPages(page: Doc) {
  const links = new Map<string, Doc>();
  for (const { href } of page.data.extractedReferences ?? []) {
    if (!href.startsWith("/") || href.startsWith("//")) continue;
    const target = fromUrl(href);
    if (target && target.url !== page.url) links.set(target.url, target);
  }
  return categories
    .filter(
      ({ type }) => page.data.docType !== "tutorial" || type !== "tutorial",
    )
    .map(({ group, type }) => ({
      group,
      pages: [...links.values()].filter((doc) => doc.data.docType === type),
    }))
    .filter(({ pages }) => pages.length > 0);
}
