import type { Metadata } from "next";
import type { ReactNode } from "react";
import "./globals.css";
import "./motion.css";
import "./auth.css";
import "./design.css";
import { Providers } from "@/components/providers";
export const metadata: Metadata = {
  title: { default: "Butaca", template: "%s | Butaca" },
  description: "Sistema de venta y reserva de entradas para eventos.",
};
export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="es">
      <body>
        <Providers>{children}</Providers>
      </body>
    </html>
  );
}
