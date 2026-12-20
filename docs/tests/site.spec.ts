import { readdirSync, readFileSync } from "node:fs";
import path from "node:path";
import { expect, test } from "@playwright/test";
import matter from "gray-matter";

test.beforeEach(async ({ context, baseURL }) => {
  await context.route("**/*", async (route) => {
    const url = new URL(route.request().url());
    if (url.origin === baseURL) return route.continue();
    await route.abort();
    throw new Error(`Unexpected external request to ${url.origin}`);
  });
});

test.describe("without JavaScript", () => {
  test.use({ javaScriptEnabled: false });

  test("every page is readable as static HTML and Markdown", async ({
    page,
    request,
  }) => {
    const index = await request.get("/llms.txt");
    const collection = await request.get("/llms-full.txt");
    expect(index.ok()).toBe(true);
    expect(collection.ok()).toBe(true);
    const indexText = await index.text();
    const fullText = await collection.text();
    const files = readdirSync("content/docs", {
      recursive: true,
      encoding: "utf8",
    });
    for (const file of files.filter((file) => file.endsWith(".mdx"))) {
      const { data } = matter(
        readFileSync(path.join("content/docs", file), "utf8"),
      );
      const slug = file
        .split(path.sep)
        .join("/")
        .replace(/\.mdx$/, "")
        .replace(/(^|\/)index$/, "");
      const url = `/markdown/${slug || "index"}.md`;
      await page.goto(slug ? `/${slug}/` : "/");
      await expect(page.getByRole("heading", { level: 1 })).toHaveText(
        data.title,
      );
      await expect(page).toHaveTitle(`${data.title} · Galley`);
      await expect(
        page.getByRole("link", { name: "Open Markdown" }),
      ).toHaveAttribute("href", url);
      expect(indexText).toContain(`](${url})`);
      const response = await request.get(url);
      expect(response.ok(), url).toBe(true);
      const text = await response.text();
      expect(text).toContain(`# ${data.title}\n`);
      expect(text).toContain(data.description);
      expect(text).toContain(data.audience);
      for (const source of data.sources ?? []) expect(text).toContain(source);
      expect(fullText).toContain(text.trim());
    }
  });
});

test("tutorials connect in order without advancing into other sections", async ({
  page,
}) => {
  await page.goto("/");
  const article = page.getByRole("article");
  await article.getByRole("link", { name: "Tutorials" }).click();
  await article.getByRole("link", { name: "Make your first PDF" }).click();
  await expect(article.locator("h1")).toHaveText("Make your first PDF");
  await article
    .locator(':scope > div > a[href="/tutorials/small-paper/"]')
    .click();
  await expect(article.locator("h1")).toHaveText(
    "Fit the slip to a smaller sheet",
  );
  await expect(article.locator('a[href="/how-to/"]')).toHaveCount(0);
  await article
    .locator(':scope > div > a[href="/tutorials/first-pdf/"]')
    .click();
  await expect(page).toHaveURL(/\/tutorials\/first-pdf\/$/);
});

test("local search filters results and opens a matching section", async ({
  page,
}) => {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto("/");
  await page
    .getByRole("button", { name: /search/i })
    .first()
    .click();
  const dialog = page.getByRole("dialog");
  await dialog
    .getByRole("textbox", { name: "Search" })
    .fill("InvalidArgumentException");
  const guide = dialog.getByRole("button", {
    name: /Start a section on a new page/,
  });
  await expect(guide).toBeVisible();
  const filter = dialog.getByRole("button", { name: "Reference", exact: true });
  await filter.press("Enter");
  await expect(filter).toHaveAttribute("aria-pressed", "true");
  await expect(guide).toHaveCount(0);
  await dialog
    .getByRole("button", { name: "InvalidArgumentException", exact: true })
    .first()
    .click();
  await expect(dialog).toBeHidden();
  await expect(page).toHaveURL(/\/reference\/php\/?#exceptions$/);
  await expect(page.locator("#exceptions")).toBeInViewport();
  expect(errors).toEqual([]);
});

test("reference pages group related reading and list implementation files", async ({
  page,
}) => {
  await page.goto("/reference/php/");
  await page.getByText("Implementation files", { exact: true }).click();
  await expect(
    page.locator("details").getByText("src/Paper.php", { exact: true }),
  ).toBeVisible();
  const related = page.getByRole("navigation", { name: "Related reading" });
  await expect(related.locator("h3")).toHaveText([
    "How-to guides",
    "Reference",
    "Explanation",
  ]);
  await related
    .getByRole("link", { name: "How paragraphs cross pages" })
    .click();
  await expect(page).toHaveURL(/\/explanation\/pagination\/$/);
});

for (const width of [390, 1440]) {
  test(`the home page, code and reference tables fit at ${width}px`, async ({
    page,
  }) => {
    await page.setViewportSize({ width, height: 844 });
    const colorScheme = width === 390 ? "dark" : "light";
    await page.emulateMedia({ colorScheme });
    for (const url of [
      "/",
      "/tutorials/small-paper/",
      "/reference/php/",
      "/reference/html/",
    ]) {
      await page.goto(url);
      await expect(page.locator("html")).toHaveClass(new RegExp(colorScheme));
      await expect(page.locator("article h1")).toBeVisible();
      expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
        url,
      ).toBeLessThanOrEqual(width);
    }
  });
}
