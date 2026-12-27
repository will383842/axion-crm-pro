import { QueryClient } from "@tanstack/react-query";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { toast } from "sonner";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { FileContactReglages } from "@/features/settings/FileContactReglages";
import { api } from "@/lib/api";
import { renderScreen } from "../helpers/renderScreen";

const REGLAGES = {
  actif: false,
  jours: [1, 2, 3, 4, 5],
  plages: [{ debut: "10:00", fin: "13:00" }],
  feries_supplementaires: [],
  plafond_jour: 20,
  plafond_personne_30j: 4,
};

// L'écran garde les saisies non enregistrées (F1) : il lui faut un routeur, comme dans l'application.
function monter() {
  void renderScreen(<FileContactReglages />, {
    queryClient: new QueryClient(),
  });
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
      expect(put).toHaveBeenCalledWith(
        "/reglages/file-contact",
        { ...REGLAGES, actif: true },
        {},
      ),
    );
  });

  it("renvoie le jeton de l’état lu, puis celui rendu par l’enregistrement, même réécrit par la compression", async () => {
    vi.spyOn(api, "get").mockResolvedValue({
      data: REGLAGES,
      headers: { etag: `W/"${"a".repeat(32)}"` },
    });
    const put = vi.spyOn(api, "put").mockResolvedValue({
      data: REGLAGES,
      headers: { etag: `"${"b".repeat(32)}-gzip"` },
    });
    monter();

    const bouton = await screen.findByRole("button", {
      name: "Enregistrer la file de contact",
    });
    const jetons = () =>
      put.mock.calls.map((appel) => appel[2]?.headers?.["If-Match"] as unknown);
    fireEvent.click(bouton);
    await waitFor(() => expect(jetons()).toEqual([`"${"a".repeat(32)}"`]));
    await waitFor(() => expect(bouton.hasAttribute("disabled")).toBe(false));
    fireEvent.click(bouton);
    await waitFor(() =>
      expect(jetons()).toEqual([
        `"${"a".repeat(32)}"`,
        `"${"b".repeat(32)}"`,
      ]),
    );
  });

  it("modifié dans un autre onglet (409) : le dit, et montre les valeurs actuelles", async () => {
    vi.spyOn(api, "get")
      .mockResolvedValueOnce({
        data: { ...REGLAGES, actif: true },
        headers: { etag: `"${"a".repeat(32)}"` },
      })
      .mockResolvedValue({
        data: { ...REGLAGES, plafond_jour: 7 },
        headers: { etag: `"${"b".repeat(32)}"` },
      });
    const put = vi.spyOn(api, "put").mockRejectedValue({
      isAxiosError: true,
      response: { status: 409, data: { error: "version_conflict" } },
    });
    const erreur = vi.spyOn(toast, "error");
    monter();

    fireEvent.click(
      await screen.findByRole("button", {
        name: "Enregistrer la file de contact",
      }),
    );

    await waitFor(() =>
      expect(
        screen.getByLabelText<HTMLInputElement>("Personnes par jour").value,
      ).toBe("7"),
    );
    expect(
      screen.getByLabelText<HTMLInputElement>("Activer la file de contact")
        .checked,
    ).toBe(false);
    expect(erreur).toHaveBeenCalledWith(
      expect.stringMatching(/modifiés ailleurs/),
    );

    fireEvent.click(
      screen.getByRole("button", { name: "Enregistrer la file de contact" }),
    );
    await waitFor(() =>
      expect(put.mock.calls.at(-1)?.[2]?.headers?.["If-Match"]).toBe(
        `"${"b".repeat(32)}"`,
      ),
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
