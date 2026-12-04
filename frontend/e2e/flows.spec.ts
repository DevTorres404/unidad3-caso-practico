import { expect, test } from "@playwright/test";

test.describe("Multitenant end-to-end flows against live stack", () => {
  test("USER completes purchase in luna-live and switches to arena-pro without session leakage", async ({
    page,
  }) => {
    await page.goto("/");
    await expect(
      page.getByRole("heading", { name: "Luna Live Entertainment" }),
    ).toBeVisible();
    await expect(
      page.getByRole("heading", { name: "Arena Pro Deportes & Shows" }),
    ).toBeVisible();

    // Enter luna-live login
    await page.goto("/t/luna-live/ingresar");
    await page.getByRole("button", { name: /user1@luna-live\.test/ }).click();
    await page
      .getByRole("button", { name: "Iniciar sesión", exact: true })
      .click();
    await expect(page).toHaveURL(/\/t\/luna-live\/eventos/);

    // Open first published event and reserve an available seat
    await page.getByRole("link", { name: "Ver evento y asientos" }).first().click();
    await expect(page).toHaveURL(/\/t\/luna-live\/eventos\/[0-9a-f-]+/);

    const availableSeat = page
      .getByRole("button", { name: /asiento \d+: disponible/i })
      .first();
    await expect(availableSeat).toBeVisible();
    await availableSeat.click();

    await page
      .getByRole("button", { name: /Reservar mis asientos/i })
      .click();
    await expect(page).toHaveURL(/\/t\/luna-live\/reservas\/[0-9a-f-]+/);

    // Pay with default SIMULATED_CARD + APPROVE and wait for RabbitMQ worker confirmation
    await page.getByRole("button", { name: /^Pagar/ }).click();
    await expect(
      page.getByRole("heading", { name: "Tu lugar está confirmado." }),
    ).toBeVisible({ timeout: 25000 });

    await page.getByRole("link", { name: "Ver mis entradas" }).click();
    await expect(
      page.getByRole("img", { name: /Código QR de la entrada/ }),
    ).toBeVisible();
    await expect(
      page.getByRole("link", { name: "Guardar código QR" }),
    ).toHaveAttribute("download", /^TKT-.*\.svg$/);

    // Switch to arena-pro via TenantSwitcher and confirm zero session/data leakage
    await page
      .getByLabel("Cambiar de organización")
      .selectOption("arena-pro");
    await expect(page).toHaveURL(/\/t\/arena-pro$/);
    await expect(
      page.getByRole("heading", { name: "Continental Football Derby Finals" }),
    ).toBeVisible();

    // User is NOT authenticated in arena-pro even though logged in on luna-live
    await expect(
      page.getByRole("link", { name: "Iniciar sesión" }),
    ).toBeVisible();
    const storageCheck = await page.evaluate(() => ({
      luna: localStorage.getItem("butaca.session.v2.luna-live"),
      arena: localStorage.getItem("butaca.session.v2.arena-pro"),
    }));
    expect(storageCheck.luna).toBeTruthy();
    expect(storageCheck.arena).toBeNull();
  });

  test("ADMIN in luna-live is redirected away from purchase routes and views sales & sold tickets", async ({
    page,
  }) => {
    await page.goto("/t/luna-live/ingresar");
    await page.getByRole("button", { name: /admin@luna-live\.test/ }).click();
    await page
      .getByRole("button", { name: "Iniciar sesión", exact: true })
      .click();
    await expect(page).toHaveURL(/\/t\/luna-live\/admin$/);

    // Navigating to customer purchase / bookings route redirects ADMIN back to /admin
    await page.goto("/t/luna-live/reservas");
    await expect(page).toHaveURL(/\/t\/luna-live\/admin$/);

    // Open Ventas page
    await page.getByRole("link", { name: "Ventas", exact: true }).click();
    await expect(page).toHaveURL(/\/t\/luna-live\/admin\/ventas$/);
    await expect(
      page.getByRole("heading", { name: "Ventas y reservas" }),
    ).toBeVisible();
    await expect(page.getByText(/registros$/)).toBeVisible();

    // Open an event's «Boletos vendidos» tab from the sales table (or events table)
    const eventLink = page.locator("table.admin-table tbody a").first();
    await expect(eventLink).toBeVisible();
    await eventLink.click();
    await expect(page).toHaveURL(/\/t\/luna-live\/admin\/eventos\/[0-9a-f-]+/);

    await page.getByRole("button", { name: "Boletos vendidos" }).click();
    await expect(
      page.getByRole("heading", { name: "Boletos vendidos" }),
    ).toBeVisible();
    await expect(page.locator("code", { hasText: /^TKT-/ }).first()).toBeVisible();
  });

  test("SUPER_ADMIN inspects global KPIs, tenant drill-down, and creates/suspends/activates a tenant", async ({
    page,
  }) => {
    await page.goto("/platform/ingresar");
    await page
      .getByRole("button", { name: /superadmin@platform\.local/ })
      .click();
    await page
      .getByRole("button", { name: "Ingresar a la consola", exact: true })
      .click();
    await expect(page).toHaveURL(/\/platform$/);

    await expect(
      page.getByRole("heading", { name: "Consola de plataforma" }),
    ).toBeVisible();
    await expect(page.getByText("Organizaciones activas")).toBeVisible();
    await expect(page.getByText("Luna Live Entertainment")).toBeVisible();
    await expect(page.getByText("Arena Pro Deportes & Shows")).toBeVisible();

    // Drill-down into Luna Live Entertainment metrics
    await page
      .getByRole("link", { name: "Ver métricas de Luna Live Entertainment" })
      .click();
    await expect(page).toHaveURL(
      /\/platform\/tenants\/10000000-0000-4000-8000-000000000001$/,
    );
    await expect(
      page.getByRole("heading", { name: "Luna Live Entertainment" }),
    ).toBeVisible();
    await expect(
      page.getByRole("heading", { name: "Pagos e ingresos aprobados" }),
    ).toBeVisible();

    await page
      .getByRole("link", { name: "Volver al resumen de plataforma" })
      .click();
    await expect(page).toHaveURL(/\/platform$/);

    // Create a temporary test tenant, suspend it, then reactivate it (keeping demo tenants untouched)
    const slug = `e2e-org-${Date.now().toString().slice(-6)}`;
    await page.getByRole("button", { name: "Crear organización" }).click();
    await page.getByLabel("Nombre visible").fill("E2E Stage Org");
    await page.getByLabel("Identificador (slug)").fill(slug);
    await page
      .getByRole("dialog")
      .getByRole("button", { name: "Crear organización" })
      .click();

    const row = page.locator("tr", { hasText: slug });
    await expect(row).toBeVisible();
    await expect(row.getByText("Activo")).toBeVisible();

    await row.getByRole("button", { name: "Suspender" }).click();
    await expect(row.getByText("Suspendido")).toBeVisible();

    await row.getByRole("button", { name: "Activar" }).click();
    await expect(row.getByText("Activo")).toBeVisible();
  });
});
