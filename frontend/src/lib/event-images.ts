import type { Category } from "./models";

const directory = "/images/events/";
const artwork = [
  { words: ["rock", "sinfonico"], file: "rock-sinfonico.jpg" },
  { words: ["electro", "pulse"], file: "electro-pulse.jpg" },
  { words: ["copa", "continental", "futbol"], file: "copa-continental.jpg" },
  { words: ["baloncesto", "basket"], file: "gran-premio-baloncesto.jpg" },
  { words: ["circo", "solis"], file: "circo-solis.jpg" },
  { words: ["standup", "stand up", "comedia"], file: "standup-comedia.jpg" },
];

const categoryImages: Record<Category, string> = {
  CONCERT: "rock-sinfonico.jpg",
  SPORTS: "copa-continental.jpg",
  SHOW: "circo-solis.jpg",
};

/** Local artwork also works for API events without an image_url field. */
export function localEventImage(category: Category, title = ""): string {
  const normalized = title
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, " ");
  const words = ` ${normalized.trim()} `;
  const match = artwork.find(({ words: aliases }) =>
    aliases.some((alias) => words.includes(` ${alias} `)),
  );
  return directory + (match?.file ?? categoryImages[category]);
}

export function eventImage(
  category: Category,
  title?: string,
  imageUrl?: string | null,
): string {
  const source = imageUrl?.trim();
  if (
    source?.startsWith("/") &&
    !source.startsWith("//") &&
    !source.includes("\\")
  ) {
    return source;
  }
  if (source?.startsWith("https://")) {
    try {
      const url = new URL(source);
      if (url.hostname && !url.username && !url.password) return source;
    } catch {
      // Invalid API URLs use the bundled artwork instead.
    }
  }
  return localEventImage(category, title);
}
