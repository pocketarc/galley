import { z } from "zod";
import { categories } from "./categories.mjs";

export const sections = Object.fromEntries(
  categories.map(({ directory, type }) => [directory, type]),
);

const text = z.string().trim().min(1);

export const fields = {
  title: text,
  description: text,
  audience: text,
  docType: z.enum(["overview", ...Object.values(sections)]),
  sources: z.array(text).default([]),
};

export const contentSchema = z.object(fields);
