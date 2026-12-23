import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { FileContactReglages } from "@/features/settings/FileContactReglages";
import { api } from "@/lib/api";

const REGLAGES = {
  actif: false,
  jours: [1, 2, 3, 4, 5],
  plages: [{ debut: "10:00", fin: "13:00" }],
  feries_supplementaires: [],
  plafond_jour: 20,
  plafond_personne_30j: 4,
};

function monter() {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <FileContactReglages />
    </QueryClientProvider>,
  );
}

describe("V4-15 — réglages de la file de contact", () => {
  beforeEach(() => vi.restoreAllMocks());

  it("éteinte au départ ; l’activation envoie tous les réglages", async () => {
    vi.spyOn(api, "get").mockResolvedValue({ data: REGLAGES });
    const put = vi
      .spyOn(api, "put")
      .mockResolvedValue({ data: { ...REGLAGES, actif: true } });
    monter();

    const interrupteur = await screen.findByLabelText(
      "Activer la file de contact",
    );
    expect((interrupteur as HTMLInputElement).checked).toBe(false);
    fireEvent.click(interrupteur);
    fireEvent.click(
      screen.getByRole("button", { name: "Enregistrer la file de contact" }),
    );

    await waitFor(() =>
      expect(put).toHaveBeenCalledWith("/reglages/file-contact", {
        ...REGLAGES,
        actif: true,
      }),
    );
  });

  it("le plafond par jour ne se saisit pas au-delà de 20", async () => {
    vi.spyOn(api, "get").mockResolvedValue({ data: REGLAGES });
    monter();

    const plafond = await screen.findByLabelText("Personnes par jour");
    expect(plafond.getAttribute("max")).toBe("20");
  });

  it("sans le droit (403), rien ne s’affiche", async () => {
    const get = vi
      .spyOn(api, "get")
      .mockRejectedValue({
        isAxiosError: true,
        response: { status: 403, data: {} },
      });
    monter();

    await waitFor(() => expect(get).toHaveBeenCalled());
    expect(screen.queryByText("Activer la file de contact")).toBeNull();
  });
});
