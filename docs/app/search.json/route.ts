import { createFromSource } from "fumadocs-core/search/server";
import { source } from "@/lib/source";

export const dynamic = "force-static";
export const { staticGET: GET } = createFromSource(source, {
  buildIndex({ url, data }) {
    return {
      id: url,
      url,
      title: data.title,
      description: data.description,
      structuredData: data.structuredData,
      tag: data.docType,
    };
  },
});
