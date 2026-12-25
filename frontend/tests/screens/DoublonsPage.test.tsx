/**
 * GARDE — l'onglet « Doublons à vérifier » (chantier 5, 2026-09-30).
 *
 *  1. la paire montre la fiche GARDÉE et la fiche ABSORBÉE, avec leur motif ;
 *  2. « Fusionner » demande confirmation, puis appelle la bonne paire — et
 *     rien ne part si l'on refuse la confirmation ;
 *  3. « Ce ne sont pas des doublons » écarte la BONNE paire ;
 *  4. un refus du serveur (409) affiche son motif, en clair.
 *
 * Fixtures FICTIVES (dépôt public).
 */
import { afterEach, describe, it, expect, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { HttpHandler } from "msw";

import { DoublonsPage } from "@/features/doublons/DoublonsPage";
import { demoDb } from "@/demo/base";
import { handlers as handlersDemo } from "@/demo/handlers/crm/a-traiter.handlers";
import type { PaireDemo } from "@/demo/donnees/crm/a-traiter";
import { renderScreen } from "../helpers/renderScreen";
import { getJson, recordGet, recordPost } from "../msw/handlers";

// Le Toaster n'est pas monté par `renderScreen` : on observe les appels.
const notes = vi.hoisted(() => ({ succes: vi.fn(), erreur: vi.fn() }));
vi.mock("sonner", () => ({ toast: { success: notes.succes, error: notes.erreur } }));

const FICHE = {
  denomination: null,
  siren: null,
  identifiant: null,
  code_postal: "69001",
  ville: "LYON",
  site: "https://zz-club.example.invalid",
  source: "insee",
  nb_contacts: 0,
  protegee: false,
};

const PAIRE = {
  id: 41,
  motif: "nom_cp",
  motif_libelle:
    "Même nom et même code postal, sites différents ou absents (fiche sans SIREN et fiche avec SIREN)",
  score: 0.85,
  fusion_auto: false,
  garde: { ...FICHE, id: 7, denomination: "ZZ CLUB GARDE", siren: "940000007", nb_contacts: 2 },
  absorbee: {
    ...FICHE,
    id: 9,
    denomination: "ZZ Club absorbe",
    identifiant: "evt:zz-club",
    source: "evenements-pro",
    protegee: true,
  },
};

const LISTE = {
  data: [PAIRE],
  meta: {
    total: 1,
    page: 1,
    per_page: 50,
    par_motif: { nom_cp: 1 },
    adresses_partagees: { cabinet_comptable: 3 },
    motifs: { nom_cp: PAIRE.motif_libelle, nom_cp_site: "Même nom, même code postal et même site" },
  },
};

async function monter(handlers: HttpHandler[] = []) {
  const liste = recordGet("/doublons", LISTE);
  await renderScreen(<DoublonsPage />, {
    path: "/doublons",
    handlers: [liste.handler, ...handlers],
    landingRoutes: ["/companies/$companyId"],
  });
  await screen.findByText("ZZ CLUB GARDE");
  return liste;
}

afterEach(() => {
  vi.restoreAllMocks();
  notes.succes.mockReset();
  notes.erreur.mockReset();
});

describe("onglet Doublons à vérifier", () => {
  it("montre la fiche gardée, la fiche absorbée, le motif et les adresses partagées", async () => {
    await monter();

    const paire = within(screen.getByTestId("paire-41"));
    expect(paire.getByText(PAIRE.motif_libelle)).toBeInTheDocument();
    expect(paire.getByText("Fiche gardée")).toBeInTheDocument();
    expect(paire.getByText("Fiche absorbée (corbeille)")).toBeInTheDocument();
    expect(paire.getByText("SIREN 940000007")).toBeInTheDocument();
    expect(paire.getByText("Identifiant evt:zz-club")).toBeInTheDocument();
    expect(paire.getByText(/protégée/)).toBeInTheDocument();
    expect(screen.getByText(/3 cabinet comptable/)).toBeInTheDocument();
  });

  it("« Fusionner » demande confirmation puis fusionne CETTE paire", async () => {
    const confirmer = vi.spyOn(window, "confirm").mockReturnValue(true);
    const fusion = recordPost("/doublons/41/fusionner", { fusion_id: 5 });
    await monter([fusion.handler]);

    await userEvent.click(screen.getByRole("button", { name: "Fusionner" }));

    await waitFor(() => expect(fusion.bodies).toHaveLength(1));
    expect(confirmer).toHaveBeenCalledTimes(1);
    expect(String(confirmer.mock.calls[0]?.[0])).toContain("ZZ Club absorbe");
  });

  it("témoin : confirmation refusée, AUCUNE fusion ne part", async () => {
    const confirmer = vi.spyOn(window, "confirm").mockReturnValue(false);
    const fusion = recordPost("/doublons/41/fusionner", { fusion_id: 5 });
    await monter([fusion.handler]);

    await userEvent.click(screen.getByRole("button", { name: "Fusionner" }));

    expect(confirmer).toHaveBeenCalledTimes(1);
    // La confirmation est synchrone : si un envoi devait partir, il serait
    // déjà enregistré après ce tour de boucle.
    await new Promise((r) => setTimeout(r, 50));
    expect(fusion.bodies).toHaveLength(0);
  });

  it("« Ce ne sont pas des doublons » écarte CETTE paire", async () => {
    const ignorer = recordPost("/doublons/41/ignorer", { ok: true });
    await monter([ignorer.handler]);

    await userEvent.click(screen.getByRole("button", { name: "Ce ne sont pas des doublons" }));

    await waitFor(() => expect(ignorer.bodies).toHaveLength(1));
  });

  it("un refus du serveur affiche son motif", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    const refus = recordPost(
      "/doublons/41/fusionner",
      { error: "sirens_differents", message: "Les deux fiches portent deux SIREN différents." },
      409,
    );
    await monter([refus.handler]);

    await userEvent.click(screen.getByRole("button", { name: "Fusionner" }));

    await waitFor(() =>
      expect(notes.erreur).toHaveBeenCalledWith("Les deux fiches portent deux SIREN différents."),
    );
    expect(notes.succes).not.toHaveBeenCalled();
  });
});

describe("production : un serveur qui n'annonce rien ne montre rien de nouveau (DM1-ATR)", () => {
  it("sans `fusions_recentes` ni Envoi : ni annulation, ni bilan, ni sur-titre, et la fusion ne propose pas « Annuler »", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    const fusion = recordPost("/doublons/41/fusionner", { fusion_id: 5 });
    await monter([fusion.handler]);

    expect(screen.queryByRole("button", { name: /Annuler la fusion/ })).toBeNull();
    expect(screen.queryByText("Fusions récentes")).toBeNull();
    expect(screen.queryByText("Paires à vérifier")).toBeNull();
    expect(document.querySelector("[data-sur-titre]")).toBeNull();

    await userEvent.click(screen.getByRole("button", { name: "Fusionner" }));
    await waitFor(() => expect(notes.succes).toHaveBeenCalledTimes(1));
    // Aucune action « Annuler » n'accompagne le message : elle appellerait une route absente.
    expect(notes.succes.mock.calls[0]?.[1]).toBeUndefined();
  });
});

describe("Annuler une fusion (D1)", () => {
  const FUSION = { id: 5, garde: "ZZ Gardee", absorbee: "ZZ Absorbee", faite_le: "2026-12-20T09:00:00+00:00" };
  const BILAN = { remis: 3, non_retrouves: 0, champs_remis: 1, champs_modifies_depuis: 0, taches_suivies: 0, refus_suivis: 0, adresses_partagees: 0, personnes_retirees: 0 };
  const AVEC = { ...LISTE, meta: { ...LISTE.meta, fusions_recentes: [FUSION] } };
  const annuler = (bilan: object = BILAN) => recordPost("/doublons/fusions/5/annuler", { ok: true, bilan });

  async function ouvrir(handlers: HttpHandler[]) {
    // Le premier gestionnaire qui répond l'emporte : la liste ci-dessous, pas celle de `monter`.
    await renderScreen(<DoublonsPage />, { path: "/doublons", handlers: [recordGet("/doublons", AVEC).handler, ...handlers], landingRoutes: ["/companies/$companyId"] });
    await userEvent.click(await screen.findByRole("button", { name: "Annuler la fusion n° 5" }));
    return within(await screen.findByRole("dialog", { name: "Annuler la fusion n° 5 ?" }));
  }

  it("demande d'abord au serveur, dit ce qui revient et ce qui ne revient pas, et n'annule qu'après confirmation", async () => {
    const route = annuler();
    const dialogue = await ouvrir([route.handler]);

    const revient = within(await dialogue.findByRole("list", { name: "Ce qui revient" }));
    expect(revient.getByText(/« ZZ Absorbee » sort de la corbeille/)).toBeVisible();
    expect(revient.getByText(/3 éléments rattachés par la fusion/)).toBeVisible();
    expect(revient.getByText(/1 information recopiée/)).toBeVisible();
    const reste = within(dialogue.getByRole("list", { name: "Ce qui ne revient pas" }));
    expect(reste.getByText(/ajouté depuis la fusion reste sur « ZZ Gardee »/)).toBeVisible();
    expect(reste.getByText(/refus de contact et les adresses en erreur restent en place/)).toBeVisible();
    expect(route.bodies).toEqual([{ a_blanc: true }]);

    await userEvent.click(dialogue.getByRole("button", { name: "Annuler la fusion" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(route.bodies).toEqual([{ a_blanc: true }, {}]);
    expect(notes.succes).toHaveBeenCalledWith("Fusion annulée : les deux fiches sont rétablies.");
    // Le bouton d'origine disparaît avec sa ligne : le clavier repart de la page, pas de nulle part.
    await waitFor(() => expect(document.activeElement).toHaveAccessibleName("Doublons à vérifier et fusions récentes"));
  });

  it("dit ce qui a bougé depuis, et les refus qui suivent la personne", async () => {
    const route = annuler({ ...BILAN, non_retrouves: 2, champs_modifies_depuis: 1, taches_suivies: 1, refus_suivis: 1 });
    const dialogue = await ouvrir([route.handler]);

    expect(await dialogue.findByText(/2 éléments déplacés ou retirés depuis restent où ils sont/)).toBeVisible();
    expect(dialogue.getByText(/1 information corrigée depuis est gardée sur « ZZ Gardee »/)).toBeVisible();
    expect(dialogue.getByText(/1 tâche suit la personne concernée/)).toBeVisible();
    expect(dialogue.getByText(/1 personne a refusé un contact pendant la fusion : le même refus est posé sur sa fiche qui revient, même si son adresse ou son numéro diffère/)).toBeVisible();
  });

  it.each([
    [1, /fermée pour tous ceux qui la portent, dans tous les espaces\. Ici, 1 autre fiche la porte/],
    [3, /Ici, 3 autres fiches la portent/],
  ])("prévient que l'ancienne adresse sera fermée pour tous : %i autre(s)", async (adresses_partagees, phrase) => {
    const dialogue = await ouvrir([annuler({ ...BILAN, refus_suivis: 1, adresses_partagees }).handler]);
    expect(await dialogue.findByText(phrase)).toBeVisible();
  });

  it("dit qu'une personne retirée à la main de la fiche gardée revient par l'autre", async () => {
    const dialogue = await ouvrir([annuler({ ...BILAN, personnes_retirees: 1 }).handler]);
    expect(await dialogue.findByText(/1 personne que vous aviez retirée à la main de « ZZ Gardee » sera de nouveau visible sur « ZZ Absorbee »/)).toBeVisible();
  });

  it("ne parle pas d'adresse partagée quand personne d'autre ne la porte", async () => {
    const dialogue = await ouvrir([annuler({ ...BILAN, refus_suivis: 1 }).handler]);
    await dialogue.findByRole("list", { name: "Ce qui revient" });
    expect(dialogue.queryByText(/tous ceux qui la portent/)).toBeNull();
  });

  it("au clavier, « Garder la fusion » et Échap ferment sans rien annuler, et rendent le focus", async () => {
    const route = annuler();
    const dialogue = await ouvrir([route.handler]);
    await dialogue.findByRole("list", { name: "Ce qui revient" });
    await userEvent.click(dialogue.getByRole("button", { name: "Garder la fusion" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(screen.getByRole("button", { name: "Annuler la fusion n° 5" })).toHaveFocus();

    await userEvent.keyboard("{Enter}");
    await screen.findByRole("dialog");
    await userEvent.keyboard("{Escape}");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(route.bodies.every((b) => (b as { a_blanc?: boolean }).a_blanc === true)).toBe(true);
  });

  it("un refus du serveur est dit dans la fenêtre, sans bouton pour confirmer", async () => {
    const refus = recordPost("/doublons/fusions/5/annuler", { error: "absorbee_modifiee", message: "La fiche absorbée a changé." }, 409);
    const dialogue = await ouvrir([refus.handler]);

    expect(await dialogue.findByRole("alert")).toHaveTextContent("La fiche absorbée a changé.");
    expect(dialogue.queryByRole("button", { name: "Annuler la fusion" })).toBeNull();
  });

  it("sans le droit de supprimer, le bouton n'apparaît pas, même si la liste l'annonçait", async () => {
    await renderScreen(<DoublonsPage />, {
      path: "/doublons",
      handlers: [recordGet("/doublons", AVEC).handler, getJson("/auth/me", { user: { id: "u" }, roles: [], permissions: ["companies.view", "companies.update"] })],
      landingRoutes: ["/companies/$companyId"],
    });
    await screen.findByText("ZZ CLUB GARDE");
    await waitFor(() => expect(screen.queryByRole("button", { name: /Annuler la fusion/ })).toBeNull());
  });
});

describe("Doublons à vérifier avec le faux serveur de démo (DM1-ATR)", () => {
  async function monterDemo() {
    await renderScreen(<DoublonsPage />, {
      path: "/doublons",
      handlers: handlersDemo,
      landingRoutes: ["/companies/$companyId"],
    });
    await screen.findAllByTestId(/^paire-/);
  }
  const paires = () => screen.queryAllByTestId(/^paire-/);

  afterEach(() => demoDb.reinitialiser());

  it("fusionner une paire puis « Annuler » la rétablit", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    await monterDemo();
    const avant = paires().length;
    expect(avant).toBe(12);

    await userEvent.click(screen.getAllByRole("button", { name: "Fusionner" })[0]!);
    await waitFor(() => expect(paires()).toHaveLength(avant - 1));

    const annuler = await screen.findByRole("button", { name: /Annuler la fusion/ });
    await userEvent.click(annuler);
    await userEvent.click(await screen.findByRole("button", { name: "Annuler la fusion" }));
    await waitFor(() => expect(paires()).toHaveLength(avant));
    expect(screen.queryByRole("button", { name: /Annuler la fusion/ })).toBeNull();
  });

  it("écarter une autre paire la retire de la file", async () => {
    await monterDemo();
    const avant = paires().length;

    await userEvent.click(screen.getAllByRole("button", { name: "Ce ne sont pas des doublons" })[1]!);
    await waitFor(() => expect(paires()).toHaveLength(avant - 1));
  });

  it("ne supprime aucune fiche : la fiche absorbée est mise à la corbeille, jamais effacée", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    const nbFiches = demoDb.entreprises.compter();
    await monterDemo();
    await userEvent.click(screen.getAllByRole("button", { name: "Fusionner" })[0]!);
    await waitFor(() => expect(paires()).toHaveLength(11));
    expect(demoDb.entreprises.compter()).toBe(nbFiches);
    // La fiche absorbée porte le marqueur de corbeille ; « Annuler » le retire.
    const zonePaires = () => demoDb.zone<PaireDemo>("a-traiter", "paires");
    const fusionnee = zonePaires().filtrer((p) => p.statut === "fusionnee");
    expect(fusionnee).toHaveLength(1);
    expect(fusionnee[0]!.absorbee.a_la_corbeille).toBe(true);
    expect(fusionnee[0]!.garde.a_la_corbeille).toBe(false);

    await userEvent.click(await screen.findByRole("button", { name: /Annuler la fusion n°/ }));
    await userEvent.click(await screen.findByRole("button", { name: "Annuler la fusion" }));
    await waitFor(() => expect(paires()).toHaveLength(12));
    expect(zonePaires().trouver(fusionnee[0]!.id)?.absorbee.a_la_corbeille).toBe(false);
    expect(demoDb.entreprises.compter()).toBe(nbFiches);
  });
});
