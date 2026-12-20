# Galley documentation

The documentation site uses Fumadocs and Next.js to generate static HTML. Search uses a local index. Galley's PHP renderer runs independently of the site, Node.js and Chromium.

Use Node.js 22 or later and npm. From this directory, install the dependencies and start the development server.

```sh
npm ci
npm run dev
```

Open `http://127.0.0.1:3000`.

Run `npm run check` to check the content, formatting and types and build the static site in `out/`. To preview the build, stop the development server and run `npm run preview`. The preview uses Python 3 and serves the site on the same port.

The browser tests use Python 3 and Chromium. Run `npm run test:install` once to install Chromium. After `npm run check` finishes, run `npm run test:site` to test the static build.

## Writing pages

Write pages in MDX under `content/docs/`. Give each page a title, description, audience and `docType`. Set `docType` to `overview` for index pages. For every other page, list the repository paths that support its claims in `sources`.

- `tutorials/` (`tutorial`): Guide a new user through an exercise. Give them a way to check the result.
- `how-to/` (`how-to`): Show readers who know the basics how to solve a specific problem.
- `reference/` (`reference`): Specify inputs, outputs, errors and limits.
- `explanation/` (`explanation`): Explain how the renderer works and why it behaves that way.

Add the page to its directory's `meta.json`. Link to it from the section index. Start page headings at level two. Use links relative to the site root, such as `/reference/html/`.

Run `npm run check:content` to check navigation, links, heading anchors and source paths. For each source path, the checker verifies that the file exists. Read the code and run the examples to check the page's claims.
