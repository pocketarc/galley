import { DocsLayout } from "fumadocs-ui/layouts/docs";
import { BookOpenText } from "lucide-react";
import type { Metadata } from "next";
import type { ReactNode } from "react";
import { Provider } from "@/components/provider";
import { source } from "@/lib/source";
import "./global.css";

export const metadata: Metadata = {
  title: { default: "Galley", template: "%s · Galley" },
};

export default function Layout({ children }: { children: ReactNode }) {
  return (
    <html lang="en" suppressHydrationWarning>
      <body>
        <Provider>
          <DocsLayout
            tree={source.pageTree}
            tabs={false}
            nav={{
              title: (
                <span className="masthead">
                  <BookOpenText aria-hidden="true" /> Galley <span>/ Docs</span>
                </span>
              ),
              url: "/",
            }}
          >
            {children}
          </DocsLayout>
        </Provider>
      </body>
    </html>
  );
}
