"use client";

import { useDocsSearch } from "fumadocs-core/search/client";
import { staticClient } from "fumadocs-core/search/client/orama-static";
import {
  SearchDialog,
  SearchDialogClose,
  SearchDialogContent,
  SearchDialogFooter,
  SearchDialogHeader,
  SearchDialogIcon,
  SearchDialogInput,
  SearchDialogList,
  SearchDialogOverlay,
  type SharedProps,
} from "fumadocs-ui/components/dialog/search";
import { useState } from "react";
import { categories } from "@/lib/categories.mjs";

const filters = [{ type: undefined, group: "All" }, ...categories];

export default function Search(props: SharedProps) {
  const [tag, setTag] = useState<string>();
  const { search, setSearch, query } = useDocsSearch({
    client: staticClient({ from: "/search.json", tag }),
  });

  return (
    <SearchDialog
      {...props}
      search={search}
      onSearchChange={setSearch}
      isLoading={query.isLoading}
    >
      <SearchDialogOverlay />
      <SearchDialogContent>
        <SearchDialogHeader>
          <SearchDialogIcon />
          <SearchDialogInput aria-label="Search" />
          <SearchDialogClose />
        </SearchDialogHeader>
        <SearchDialogList
          className="results"
          items={query.data === "empty" ? null : query.data}
        />
        <SearchDialogFooter>
          <fieldset
            className="filters"
            aria-label="Filter by page type"
            onKeyDown={(event) => {
              if (["Enter", "ArrowDown", "ArrowUp"].includes(event.key))
                event.stopPropagation();
            }}
          >
            {filters.map(({ type, group }) => (
              <button
                type="button"
                key={group}
                aria-pressed={tag === type}
                onClick={() => setTag(type)}
              >
                {group}
              </button>
            ))}
          </fieldset>
        </SearchDialogFooter>
      </SearchDialogContent>
    </SearchDialog>
  );
}
