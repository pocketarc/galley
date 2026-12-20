import { readdirSync, readFileSync, realpathSync, statSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import GithubSlugger from "github-slugger";
import matter from "gray-matter";
import { toString as headingText } from "mdast-util-to-string";
import remarkGfm from "remark-gfm";
import remarkMdx from "remark-mdx";
import remarkParse from "remark-parse";
import { unified } from "unified";
import { visit } from "unist-util-visit";
import { contentSchema, sections } from "../lib/content-schema.mjs";

const root = fileURLToPath(new URL("../../", import.meta.url));
const contentRoot = path.join(root, "docs/content/docs");
const parser = unified().use(remarkParse).use(remarkGfm).use(remarkMdx);
const pages = new Map();
const errors = [];

function check(file, run) {
  try {
    run(readFileSync(path.join(contentRoot, file), "utf8"));
  } catch (error) {
    errors.push(`${file}: ${error.message}`);
  }
}

function isSource(file) {
  if (path.isAbsolute(file) || file.split("/").includes("..")) return false;
  try {
    const resolved = realpathSync(path.join(root, file));
    return resolved.startsWith(root) && statSync(resolved).isFile();
  } catch {
    return false;
  }
}

function inspect(file, text) {
  const { data, content } = matter(text);
  const { sources, docType } = contentSchema.parse(data);
  const directory = path.posix.dirname(file);
  const index = path.basename(file) === "index.mdx";
  if (directory !== "." && !Object.hasOwn(sections, directory))
    throw new Error("Place this page directly in a documentation section.");
  const expected = index ? "overview" : sections[directory];
  if (!expected || docType !== expected)
    throw new Error(`Expected ${expected ?? "a section directory"}.`);
  if (!content.trim()) throw new Error("Missing page content.");
  if (!index && !sources.length) errors.push(`${file}: add sources.`);
  for (const source of sources) {
    if (!isSource(source)) errors.push(`${file}: invalid source ${source}.`);
  }

  const anchors = new Set();
  const links = [];
  const slugger = new GithubSlugger();
  let depth = 1;
  visit(parser.parse(content), (node) => {
    if (node.type === "heading") {
      const title = headingText(node);
      if (node.depth === 1 || node.depth > depth + 1)
        errors.push(`${file}: invalid heading level for ${title}.`);
      depth = node.depth;
      anchors.add(slugger.slug(title));
    }
    if (["link", "image", "definition"].includes(node.type))
      links.push(node.url);
    if (["mdxJsxFlowElement", "mdxJsxTextElement"].includes(node.type)) {
      for (const attribute of node.attributes) {
        if (
          ["href", "src"].includes(attribute.name) &&
          typeof attribute.value === "string"
        )
          links.push(attribute.value);
      }
    }
  });
  const route = path.posix.join(
    "/",
    directory,
    index ? "" : path.basename(file, ".mdx"),
  );
  pages.set(route, { file, links, anchors });
}

const files = readdirSync(contentRoot, { recursive: true }).map((file) =>
  file.split(path.sep).join("/"),
);
for (const file of files) {
  if (file.endsWith(".mdx")) check(file, (text) => inspect(file, text));
  if (file.endsWith(".md")) errors.push(`${file}: use .mdx for pages.`);
}

for (const [route, { file, links }] of pages) {
  for (const href of links) {
    if (/^(https?:|mailto:)/.test(href)) continue;
    try {
      const base = route === "/" ? "/" : `${route}/`;
      const url = new URL(href, `https://docs.invalid${base}`);
      const target = decodeURIComponent(url.pathname).replace(/\/$/, "") || "/";
      const page = pages.get(target);
      if (
        url.origin !== "https://docs.invalid" ||
        !page ||
        (url.hash && !page.anchors.has(decodeURIComponent(url.hash.slice(1))))
      )
        errors.push(`${file}: broken link ${href}.`);
    } catch {
      errors.push(`${file}: invalid URL ${href}.`);
    }
  }
}

for (const section of ["", ...Object.keys(sections)]) {
  const meta = path.posix.join(section, "meta.json");
  const index = pages.get(section ? `/${section}` : "/");
  if (!index) errors.push(`${meta}: missing index.mdx.`);
  const entries = section
    ? files
        .filter(
          (file) =>
            file.endsWith(".mdx") && path.posix.dirname(file) === section,
        )
        .map((file) => path.basename(file, ".mdx"))
    : ["index", ...Object.keys(sections)];
  check(meta, (text) => {
    const order = JSON.parse(text).pages;
    if (
      !Array.isArray(order) ||
      new Set(order).size !== order.length ||
      order.length !== entries.length ||
      !entries.every((entry) => order.includes(entry))
    )
      throw new Error(`List each entry once: ${entries.join(", ")}.`);
  });
  for (const entry of entries) {
    if (entry === "index") continue;
    const url = path.posix.join("/", section, entry);
    if (index && !index.links.some((href) => href.replace(/\/$/, "") === url))
      errors.push(`${index.file}: add a link to ${url}/.`);
  }
}

if (errors.length) {
  console.error(errors.join("\n"));
  process.exitCode = 1;
} else {
  console.log(
    `Checked ${pages.size} pages, links, headings, navigation and sources.`,
  );
}
