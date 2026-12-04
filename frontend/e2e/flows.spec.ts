import { expect, test } from "@playwright/test";

test.describe("Unified marketplace end-to-end flows against live stack", () => {
  test("unauthenticated catalog shows both organizers and USER purchases across Luna Live and Arena Pro with consolidated history", async ({
    page,
  }) => {
    // 1. Unauthenticated / renders unified marketplace with both Luna Live and Arena Pro
    await page.goto("/");
    await expect(
      page.getByRole("heading", { name: "Luna Symphonic Rock Night" }),
    ).toBeVisible();
    await expect(
      page.getByRole("heading", { name: "Continental Football Derby Finals" }),
    ).toBeVisible();
    await expect(
      page.getByRole("button", { name: /Luna Live Entertainment/ }),
    ).toBeVisible();
    await expect(
      page.getByRole("button", { name: /Arena Pro Deportes & Shows/ }),
    ).toBeVisible();
    await expect(page.getByLabel("Cambiar de organización")).toHaveCount(0);

    // 2. Unified /ingresar as USER -> lands on / and completes purchase on Luna Live event
    await page.goto("/ingresar");
    await page.getByRole("button", { name: /user1@luna-live\.test/ }).click();
    await page
      .getByRole("button", { name: "Iniciar sesión", exact: true })
      .click();
    await expect(page).toHaveURL(/\/$/);

    await page
      .locator(".event-card", { hasText: "Luna Symphonic Rock Night" })
      .getByRole("link", { name: "Ver evento y asientos" })
      .click();
    await expect(page).toHaveURL(/\/eventos\/[0-9a-f-]+$/);
    await expect(page.getByText("Luna Live Entertainment")).toBeVisible();

    const lunaSeat = page
      .getByRole("button", { name: /asiento \d+: disponible/i })
      .first();
    await expect(lunaSeat).toBeVisible();
    await lunaSeat.click();
    await page.getByRole("button", { name: /Reservar mis asientos/i }).click();
    await expect(page).toHaveURL(/\/reservas\/[0-9a-f-]+$/);

    await page.getByRole("button", { name: /^Pagar/ }).click();
    await expect(
      page.getByRole("heading", { name: "Tu lugar está confirmado." }),
    ).toBeVisible({ timeout: 25000 });

    await page.getByRole("link", { name: "Ver mis entradas" }).click();
    await expect(page).toHaveURL(/\/reservas\/[0-9a-f-]+\/entradas$/);
    await expect(
      page.getByRole("img", { name: /Código QR de la entrada/ }).first(),
    ).toBeVisible();
    await expect(
      page.getByRole("link", { name: "Guardar código QR" }).first(),
    ).toHaveAttribute("download", /^TKT-.*\.svg$/);

    // Purchase a second ticket from Arena Pro Deportes & Shows using the same USER session
    await page.goto("/");
    await page
      .getByRole("button", { name: /Arena Pro Deportes & Shows/ })
      .click();
    await page
      .locator(".event-card", { hasText: "Continental Football Derby Finals" })
      .getByRole("link", { name: "Ver evento y asientos" })
      .click();
    await expect(page).toHaveURL(/\/eventos\/[0-9a-f-]+$/);
    await expect(page.getByText("Arena Pro Deportes & Shows")).toBeVisible();

    const arenaSeat = page
      .getByRole("button", { name: /asiento \d+: disponible/i })
      .first();
    await expect(arenaSeat).toBeVisible();
    await arenaSeat.click();
    await page.getByRole("button", { name: /Reservar mis asientos/i }).click();
    await expect(page).toHaveURL(/\/reservas\/[0-9a-f-]+$/);

    await page.getByRole("button", { name: /^Pagar/ }).click();
    await expect(
      page.getByRole("heading", { name: "Tu lugar está confirmado." }),
    ).toBeVisible({ timeout: 25000 });

    // Verify consolidated cross-tenant /mis-reservas and unified butaca.session.v3
    await page.goto("/mis-reservas");
    await expect(
      page.getByRole("heading", { name: "Mis reservas" }),
    ).toBeVisible();
    await expect(
      page
        .locator(".booking-list-item", { hasText: "Luna Live Entertainment" })
        .first(),
    ).toBeVisible();
    await expect(
      page
        .locator(".booking-list-item", {
          hasText: "Arena Pro Deportes & Shows",
        })
        .first(),
    ).toBeVisible();

    const sessionKeyPresent = await page.evaluate(() =>
      Boolean(localStorage.getItem("butaca.session.v3")),
    );
    expect(sessionKeyPresent).toBe(true);
  });

  test("ADMIN logs in via /ingresar, stays isolated in /admin without purchase links, and views sales & sold tickets", async ({
    page,
  }) => {
    await page.goto("/ingresar");
    await page.getByRole("button", { name: /admin@luna-live\.test/ }).click();
    await page
      .getByRole("button", { name: "Iniciar sesión", exact: true })
      .click();
    await expect(page).toHaveURL(/\/admin$/);

    // Shell must have zero TenantSwitcher and zero purchase/catalog links
    await expect(page.getByRole("combobox")).toHaveCount(0);
    await expect(page.getByLabel("Cambiar de organización")).toHaveCount(0);
    const navHrefs = await page
      .locator("aside nav a")
      .evaluateAll((links) => links.map((a) => a.getAttribute("href")));
    expect(navHrefs).toEqual(["/admin", "/admin/eventos", "/admin/ventas"]);
    expect(navHrefs).not.toContain("/");
    expect(navHrefs).not.toContain("/mis-reservas");

    // Manual navigation to / or /platform redirects ADMIN back to /admin
    await page.goto("/");
    await expect(page).toHaveURL(/\/admin$/);
    await page.goto("/platform");
    await expect(page).toHaveURL(/\/admin$/);

    // Open /admin/ventas and verify tenant-scoped bookings + sold tickets tab
    await page.getByRole("link", { name: "Ventas y boletos" }).click();
    await expect(page).toHaveURL(/\/admin\/ventas$/);
    await expect(
      page.getByRole("heading", { name: "Ventas y boletos" }),
    ).toBeVisible();
    await expect(page.getByText(/registros$/)).toBeVisible();
    await expect(
      page.getByText("Arena Pro Deportes & Shows"),
    ).toHaveCount(0);

    const eventLink = page.locator("table.admin-table tbody a").first();
    await expect(eventLink).toBeVisible();
    await eventLink.click();
    await expect(page).toHaveURL(/\/admin\/eventos\/[0-9a-f-]+$/);

    await page.getByRole("button", { name: "Boletos vendidos" }).click();
    await expect(
      page.getByRole("heading", { name: "Boletos vendidos" }),
    ).toBeVisible();
    await expect(
      page.locator("code", { hasText: /^TKT-/ }).first(),
    ).toBeVisible();

    // Legacy /t/luna-live/admin redirects cleanly to /admin while authenticated
    await page.goto("/t/luna-live/admin");
    await expect(page).toHaveURL(/\/admin$/);
  });

  test("SUPER_ADMIN logs in via /ingresar, stays isolated in /platform, manages tenants, and suspended tenants are excluded from /", async ({
    page,
    browser,
  }) => {
    // /platform/ingresar redirects cleanly to unified /ingresar
    await page.goto("/platform/ingresar");
    await expect(page).toHaveURL(/\/ingresar$/);

    await page
      .getByRole("button", { name: /superadmin@platform\.local/ })
      .click();
    await page
      .getByRole("button", { name: "Iniciar sesión", exact: true })
      .click();
    await expect(page).toHaveURL(/\/platform$/);

    // Shell must have zero TenantSwitcher and zero purchase/catalog links
    await expect(page.getByRole("combobox")).toHaveCount(0);
    await expect(page.getByLabel("Cambiar de organización")).toHaveCount(0);
    const platformNavHrefs = await page
      .locator("aside nav a")
      .evaluateAll((links) => links.map((a) => a.getAttribute("href")));
    expect(platformNavHrefs).toEqual(["/platform"]);

    // Manual navigation to / or /admin redirects SUPER_ADMIN back to /platform
    await page.goto("/");
    await expect(page).toHaveURL(/\/platform$/);
    await page.goto("/admin");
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

    // Create a temporary tenant, suspend it, and reactivate it
    const slug = `e2e-org-${Date.now().toString().slice(-6)}`;
    await page.getByRole("button", { name: "Crear organización" }).click();
    await page.getByLabel("Nombre visible").fill("E2E Stage Org");
    await page.getByLabel("Identificador (slug)").fill(slug);
    await page
      .getByRole("dialog")
      .getByRole("button", { name: "Crear organización" })
      .click();

    const tempRow = page.locator("tr", { hasText: slug });
    await expect(tempRow).toBeVisible();
    await expect(tempRow.getByText("Activo")).toBeVisible();
    await tempRow.getByRole("button", { name: "Suspender" }).click();
    await expect(tempRow.getByText("Suspendido")).toBeVisible();
    await tempRow.getByRole("button", { name: "Activar" }).click();
    await expect(tempRow.getByText("Activo")).toBeVisible();

    // Suspend arena-pro temporarily and verify unauthenticated / excludes its events and badge
    const arenaRow = page.locator("tr", { hasText: "arena-pro" });
    try {
      await arenaRow.getByRole("button", { name: "Suspender" }).click();
      await expect(arenaRow.getByText("Suspendido")).toBeVisible();

      const publicContext = await browser.newContext();
      const publicPage = await publicContext.newPage();
      await publicPage.goto("/");
      await expect(
        publicPage.getByRole("heading", { name: "Luna Symphonic Rock Night" }),
      ).toBeVisible();
      await expect(
        publicPage.getByRole("heading", {
          name: "Continental Football Derby Finals",
        }),
      ).toHaveCount(0);
      await expect(
        publicPage.getByRole("button", {
          name: /Arena Pro Deportes & Shows/,
        }),
      ).toHaveCount(0);
      await publicContext.close();
    } finally {
      if (await arenaRow.getByRole("button", { name: "Activar" }).isVisible()) {
        await arenaRow.getByRole("button", { name: "Activar" }).click();
        await expect(arenaRow.getByText("Activo")).toBeVisible();
      }
    }
  });

  test("legacy /t/luna-live and /t/luna-live/admin URLs redirect cleanly without 404", async ({
    page,
  }) => {
    const res1 = await page.goto("/t/luna-live");
    expect(res1?.status()).toBeLessThan(400);
    await expect(page).toHaveURL(/\/\?tenant=luna-live$/);
    await expect(
      page.getByRole("heading", { name: "Luna Symphonic Rock Night" }),
    ).toBeVisible();

    const res2 = await page.goto("/t/luna-live/admin");
    expect(res2?.status()).toBeLessThan(400);
    await expect(page).toHaveURL(/\/ingresar\?next=%2Fadmin$/);
  });
});
