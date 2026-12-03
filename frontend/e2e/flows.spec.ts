import { expect, test, type Page } from "@playwright/test";
import { booking, event, seats, session } from "../src/test/fixtures";
import type { TicketEvent, Section } from "../src/lib/models";

async function gateway(page: Page) {
  let user = session.user;
  let bookingStatus = "PENDING";
  let created: TicketEvent | undefined;
  const mutationKeys: string[] = [];
  const mutations: { path: string; body: Record<string, unknown> }[] = [];
  await page.route("**/api/v1/**", async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace("/api/v1", "");
    const method = request.method();
    const json = (data: unknown, status = 200) =>
      route.fulfill({ status, json: data });
    if (method === "POST" || method === "PUT")
      mutations.push({ path, body: request.postDataJSON() });
    if (path === "/auth/login") {
      const input = request.postDataJSON();
      user = {
        ...session.user,
        email: input.email,
        role: input.email.startsWith("admin") ? "ADMIN" : "USER",
      };
      return json({ token: session.token, user, expires_in: 3600 });
    }
    if (path === "/auth/me") return json(user);
    if (path.startsWith("/users/")) return json({ data: [] });
    if (path === "/events" && method === "GET")
      return json({
        data: [event, ...(created?.status === "PUBLISHED" ? [created] : [])],
        meta: {
          current_page: 1,
          last_page: 1,
          total: created?.status === "PUBLISHED" ? 2 : 1,
        },
      });
    if (path === "/events" && method === "POST") {
      created = {
        ...event,
        ...request.postDataJSON(),
        id: "00000000-0000-4000-8000-000000000099",
        status: "DRAFT",
        sections: [],
      };
      return json({ data: created }, 201);
    }
    if (
      created &&
      path === `/events/${created.id}/sections` &&
      method === "POST"
    ) {
      const section = {
        ...request.postDataJSON(),
        id: "new-section",
        event_id: created.id,
        capacity: 6,
      } as Section;
      created.sections = [section];
      return json({ data: section }, 201);
    }
    if (created && path === `/events/${created.id}`) {
      if (method === "PUT") created = { ...created, ...request.postDataJSON() };
      return json({ data: created });
    }
    if (path === `/events/${event.id}`) return json({ data: event });
    if (path.endsWith("/seats")) return json({ data: seats });
    if (path.endsWith("/availability/summary"))
      return json({
        data: {
          event_id: event.id,
          event_cancelled: false,
          totals: { total: 3, available: 2, reserved: 0, sold: 1 },
          sections: [],
        },
      });
    if (path === "/bookings" && method === "POST") {
      mutationKeys.push(request.headers()["idempotency-key"]);
      return json({ data: { ...booking, status: bookingStatus } }, 201);
    }
    if (path === "/payments" && method === "POST") {
      mutationKeys.push(request.headers()["idempotency-key"]);
      bookingStatus = "CONFIRMED";
      return json(
        { data: { id: "payment", status: "APPROVED", booking_id: booking.id } },
        201,
      );
    }
    if (path === `/bookings/${booking.id}/tickets`)
      return json({
        booking_id: booking.id,
        tickets: [
          {
            id: "ticket",
            ticket_code: "TKT-2026-AB12CD34",
            section_name: "VIP",
            row_label: "A",
            seat_number: 1,
            status: "ISSUED",
            qr_svg_data_uri:
              "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIzMjAiIGhlaWdodD0iMzIwIiB2aWV3Qm94PSIwIDAgMzIwIDMyMCI+PHBhdGggZD0iTTAgMGgzMjB2MzIwSDB6IiBmaWxsPSJ3aGl0ZSIvPjwvc3ZnPg==",
            qr_payload: "signed-payload",
          },
        ],
      });
    if (path === `/bookings/${booking.id}`)
      return json({ data: { ...booking, status: bookingStatus } });
    return json({ status: 404 }, 404);
  });
  return { mutationKeys, mutations };
}

test("public purchase navigates through authentication, reservation, payment and QR", async ({
  page,
}) => {
  const state = await gateway(page);
  await page.goto("/ingresar");
  await page
    .getByRole("button", { name: "Iniciar sesión", exact: true })
    .click();
  await expect(page).toHaveURL(/mis-reservas/);
  await page.goto("/");
  await page.getByRole("link", { name: "Ver evento y asientos" }).click();
  await page.getByRole("button", { name: /asiento 1: disponible/ }).click();
  await page.getByRole("button", { name: "Reservar mis asientos" }).click();
  await expect(page).toHaveURL(`/reservas/${booking.id}`);
  await page.getByRole("button", { name: /^Pagar/ }).click();
  await expect(
    page.getByRole("heading", { name: "Tu lugar está confirmado." }),
  ).toBeVisible();
  await page.getByRole("link", { name: "Ver mis entradas" }).click();
  await expect(
    page.getByRole("img", { name: /Código QR de la entrada/ }),
  ).toBeVisible();
  await expect(
    page.getByRole("link", { name: "Guardar código QR" }),
  ).toHaveAttribute("download", "TKT-2026-AB12CD34.svg");
  expect(state.mutationKeys).toHaveLength(2);
  expect(
    state.mutationKeys.every((key) => /^[0-9a-f-]{36}$/.test(key)),
  ).toBeTruthy();
  expect(state.mutationKeys[0]).not.toBe(state.mutationKeys[1]);
});

test("administrator creates a draft, adds a locality and publishes it", async ({
  page,
}) => {
  const state = await gateway(page);
  await page.goto("/ingresar");
  await page
    .getByRole("button", { name: "Administrador", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Iniciar sesión", exact: true })
    .click();
  await page.getByRole("link", { name: "Administración", exact: true }).click();
  await page.getByRole("link", { name: "Crear evento", exact: true }).click();
  await page
    .getByLabel("Nombre del evento", { exact: true })
    .fill("Evento nuevo");
  await page
    .getByLabel("Organizador", { exact: true })
    .fill(event.organizer_id);
  await page
    .getByLabel("Nombre del recinto", { exact: true })
    .fill("Teatro de Quito");
  await page.getByLabel("Dirección", { exact: true }).fill("Quito");
  await page
    .getByLabel("Fecha y hora de inicio", { exact: true })
    .fill("2027-01-15T18:00");
  await page
    .getByLabel("Fecha y hora de finalización", { exact: true })
    .fill("2027-01-15T21:00");
  await page
    .getByRole("button", { name: "Crear borrador", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "Evento nuevo", exact: true }),
  ).toBeVisible();
  await page.getByRole("button", { name: "Agregar localidad" }).click();
  await page
    .getByLabel("Nombre de la localidad", { exact: true })
    .fill("General");
  await page.getByLabel("Precio en USD", { exact: true }).fill("20.25");
  await page.getByLabel("Cantidad de filas", { exact: true }).fill("2");
  await page.getByLabel("Asientos por fila", { exact: true }).fill("3");
  await page.getByRole("button", { name: "Guardar localidad" }).click();
  await expect(page.getByRole("dialog")).not.toBeVisible();
  await page
    .getByRole("combobox", { name: "Estado", exact: true })
    .selectOption("PUBLISHED");
  await page.getByRole("button", { name: "Guardar cambios" }).click();
  await expect(
    page.getByRole("link", { name: "Ver en el sitio público" }),
  ).toBeVisible();
  expect(
    state.mutations.find((item) => item.path.endsWith("/sections"))?.body,
  ).toMatchObject({ price_cents: 2025, rows_count: 2, seats_per_row: 3 });
});
