"use client";
// Adapted from cenksari/react-ticketing-website-template (MIT); see licenses/.
import { useState } from "react";
import Image from "next/image";
import Link from "next/link";
import {
  ArrowUpRight,
  CalendarDays,
  MapPin,
  Mic2,
  Trophy,
  Drama,
} from "lucide-react";
import type { Category, TicketEvent } from "@/lib/models";
import { categories, dateTime, money } from "@/lib/rules";
import { eventImage, localEventImage } from "@/lib/event-images";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "./tenant-provider";

const icons = { CONCERT: Mic2, SPORTS: Trophy, SHOW: Drama };

export function EventArtwork({
  category,
  imageUrl,
  title,
  large = false,
}: {
  category: Category;
  imageUrl?: string | null;
  title?: string;
  large?: boolean;
}) {
  const Icon = icons[category];
  const [failedImages, setFailedImages] = useState<string[]>([]);
  const safeImage = [
    eventImage(category, title, imageUrl),
    localEventImage(category, title),
  ].find((source) => !failedImages.includes(source));
  return (
    <div
      className={`event-art art-${category.toLowerCase()} ${large ? "large" : ""} ${safeImage ? "has-image" : ""}`}
      aria-hidden={!safeImage}
    >
      {safeImage ? (
        <>
          <Image
            className="event-art-img"
            src={safeImage}
            alt={title || categories[category]}
            loading={large ? "eager" : "lazy"}
            fill
            sizes={
              large
                ? "(max-width: 760px) 100vw, 50vw"
                : "(max-width: 600px) 100vw, (max-width: 1000px) 50vw, 33vw"
            }
            unoptimized={safeImage.startsWith("https://")}
            onError={() => setFailedImages((failed) => [...failed, safeImage])}
          />
          <div className="event-art-scrim" aria-hidden />
        </>
      ) : (
        <>
          <div className="art-orbit" />
          <Icon strokeWidth={1} />
        </>
      )}
      <span>{categories[category]}</span>
    </div>
  );
}

export function EventCard({ event }: { event: TicketEvent }) {
  const { tenantSlug } = useTenant();
  const prices = event.sections?.map((section) => section.price_cents) ?? [];
  const detailHref = tenantSlug
    ? tenantPath(tenantSlug, `eventos/${event.id}`)
    : `/eventos/${event.id}`;

  return (
    <article className="event-card">
      <Link className="event-card-main" href={detailHref}>
        <h3>{event.title}</h3>
        <EventArtwork
          category={event.category}
          imageUrl={event.image_url}
          title={event.title}
        />
        <div className="event-card-info">
          <p>
            <CalendarDays />
            {dateTime(event.starts_at)}
          </p>
          <p>
            <MapPin />
            {event.venue_name}
          </p>
          <p className="event-price">
            {prices.length ? (
              <>
                Desde <strong>{money(Math.min(...prices))}</strong>
              </>
            ) : (
              "Localidades por anunciar"
            )}
          </p>
        </div>
      </Link>
      <Link className="event-card-action" href={detailHref}>
        Ver evento y asientos
        <ArrowUpRight size={18} />
      </Link>
    </article>
  );
}
