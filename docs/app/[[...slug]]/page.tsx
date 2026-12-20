import { MarkdownCopyButton } from "fumadocs-ui/layouts/docs/page";
import mdxComponents from "fumadocs-ui/mdx";
import {
  DocsBody,
  DocsDescription,
  DocsPage,
  DocsTitle,
} from "fumadocs-ui/page";
import Link from "next/link";
import { notFound } from "next/navigation";
import { categories } from "@/lib/categories.mjs";
import { markdownUrl } from "@/lib/markdown";
import { footer, relatedPages } from "@/lib/navigation";
import { source } from "@/lib/source";

type Props = { params: Promise<{ slug?: string[] }> };

export const dynamicParams = false;

export function generateStaticParams() {
  return source.generateParams();
}

async function getPage({ params }: Props) {
  return source.getPage((await params).slug) ?? notFound();
}

export async function generateMetadata(props: Props) {
  const { data } = await getPage(props);
  return { title: data.title, description: data.description };
}

export default async function Page(props: Props) {
  const page = await getPage(props);
  const { body: Content, docType, sources, toc } = page.data;
  const category = categories.find(({ type }) => type === docType);
  const related = category ? relatedPages(page) : [];
  const markdown = markdownUrl(page);

  return (
    <DocsPage
      toc={toc}
      full={!category}
      footer={footer(page)}
      breadcrumb={{ enabled: false }}
      className={category ? "article" : "article overview"}
    >
      <header className="chapter">
        <p>
          <strong>{category?.label ?? "Overview"}</strong>
          <span>For {page.data.audience}</span>
        </p>
        <DocsTitle>{page.data.title}</DocsTitle>
        <DocsDescription>{page.data.description}</DocsDescription>
      </header>
      <DocsBody>
        <Content components={mdxComponents} />
      </DocsBody>
      {related.length > 0 && (
        <nav className="related" aria-label="Related reading">
          <h2>Related reading</h2>
          {related.map(({ group, pages }) => (
            <div key={group}>
              <h3>{group}</h3>
              <ul>
                {pages.map((target) => (
                  <li key={target.url}>
                    <Link href={target.url}>{target.data.title}</Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </nav>
      )}
      {sources.length > 0 && (
        <details className="sources">
          <summary>Implementation files</summary>
          <ul>
            {sources.map((path) => (
              <li key={path}>
                <code>{path}</code>
              </li>
            ))}
          </ul>
        </details>
      )}
      <div className="actions">
        <MarkdownCopyButton key={markdown} markdownUrl={markdown} />
        <a href={markdown}>Open Markdown</a>
        <a href="/llms.txt">Markdown index</a>
      </div>
    </DocsPage>
  );
}
