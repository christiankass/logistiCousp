import { twMerge, type ClassNameValue } from "tailwind-merge";

/** Assemble des classes Tailwind ; en cas de conflit, la dernière l'emporte. */
export const cn = (...classes: ClassNameValue[]) => twMerge(...classes);
