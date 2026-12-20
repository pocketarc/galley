import { notFound } from "next/navigation";
import { markdown, markdownUrl, textResponse } from "@/lib/markdown";
import { source } from "@/lib/source";

export const dynamic = "force-static";
export const dynamicParams = false;

const pages = new Map(
  source.getPages().map((page) => [markdownUrl(page), page]),
);

export function generateStaticParams() {
  return [...pages.keys()].map((url) => ({
    slug: url.slice("/markdown/".length).split("/"),
  }));
}

export async function GET(
  _request: Request,
  { params }: { params: Promise<{ slug: string[] }> },
) {
  const { slug } = await params;
  const page = pages.get(`/markdown/${slug.join("/")}`);
  if (!page) notFound();
  return textResponse(await markdown(page));
}
