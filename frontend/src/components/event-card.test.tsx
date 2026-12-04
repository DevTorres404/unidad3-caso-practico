import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { EventArtwork, EventCard } from "./event-card";
import { event } from "@/test/fixtures";
import type { Category } from "@/lib/models";

describe("Event artwork", () => {
  it.each<[Category, string, string]>([
    ["CONCERT", "Demo · Rock Sinfónico en Quito", "rock-sinfonico.jpg"],
    ["CONCERT", "Demo · Electro Pulse Festival", "electro-pulse.jpg"],
    ["SPORTS", "Demo · Final de fútbol del Pacífico", "copa-continental.jpg"],
    ["SPORTS", "Demo · Noche de baloncesto", "gran-premio-baloncesto.jpg"],
    ["SHOW", "Demo · Circo Acrobático Solis", "circo-solis.jpg"],
    ["SHOW", "Demo · Comedia en vivo", "standup-comedia.jpg"],
  ])("uses downloaded artwork for %s: %s", (category, title, file) => {
    render(<EventArtwork category={category} title={title} />);
    expect(
      screen.getByRole("img", { name: title }).getAttribute("src"),
    ).toContain(file);
  });

  it("uses the same artwork on a card and a detail banner", () => {
    const item = { ...event, title: "Rock Sinfónico" };
    const { rerender } = render(<EventCard event={item} />);
    const cardSource = screen.getByRole("img").getAttribute("src");
    expect(screen.getByRole("img")).toHaveAttribute("loading", "lazy");
    rerender(
      <EventArtwork category={item.category} title={item.title} large />,
    );
    expect(screen.getByRole("img").getAttribute("src")).toBe(cardSource);
    expect(screen.getByRole("img")).toHaveAttribute("loading", "eager");
  });

  it("falls back from a broken API image to local artwork and then to an icon", () => {
    render(
      <EventArtwork
        category="SHOW"
        title="Stand-up comedia"
        imageUrl="https://example.com/missing.jpg"
      />,
    );
    expect(screen.getByRole("img")).toHaveAttribute(
      "src",
      "https://example.com/missing.jpg",
    );
    fireEvent.error(screen.getByRole("img"));
    expect(screen.getByRole("img").getAttribute("src")).toContain(
      "standup-comedia.jpg",
    );
    fireEvent.error(screen.getByRole("img"));
    expect(screen.queryByRole("img")).not.toBeInTheDocument();
    expect(screen.getByText("Espectáculos")).toBeInTheDocument();
  });

  it("renders the organizer badge and canonical event link on EventCard", () => {
    const item = {
      ...event,
      tenant: {
        id: "10000000-0000-4000-8000-000000000001",
        slug: "luna-live",
        name: "Luna Live Entertainment",
        status: "ACTIVE" as const,
        branding: {
          primary_color: "#e94f37",
          accent_color: "#e94f37",
          logo_url: null,
          tagline: null,
        },
      },
    };
    render(<EventCard event={item} />);
    expect(screen.getByText("Luna Live Entertainment")).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: /Ver evento y asientos/ }),
    ).toHaveAttribute("href", `/eventos/${event.id}`);
  });

  it.each([
    "javascript:alert(1)",
    "//example.com/photo.jpg",
    "/\\example.com/photo.jpg",
  ])(
    "uses a category photo for unknown events and rejects unsafe URL %s",
    (imageUrl) => {
      render(
        <EventArtwork
          category="SPORTS"
          title="Nuevo evento"
          imageUrl={imageUrl}
        />,
      );
      expect(screen.getByRole("img").getAttribute("src")).toContain(
        "copa-continental.jpg",
      );
    },
  );
});
