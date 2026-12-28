/**
 * DM5 — recette V3-V4, R1 : créer une campagne à l'écran quand l'envoi réel est fermé (boîtes et plafond grisés, comme sur le vrai serveur),
 * les 5 étapes jusqu'à la fiche, au clavier à 1280 px puis au doigt à 360 px, avec axe à chaque étape. Jouée par `demo.yml`, rien ne part.
 */
import { test, expect, type Locator, type Page } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

const OPTIONS = { offre: 'les-deux', envoiFerme: true } as const;
type Geste = (page: Page, cible: Locator) => Promise<void>;

/** Tabulation jusqu'à la cible, puis Entrée : jamais de souris. */
const auClavier: Geste = async (page, cible) => {
  await expect(cible).toBeEnabled();
  for (let i = 0; i < 80; i += 1) {
    if (await cible.evaluate((e) => e === document.activeElement)) {
      await page.keyboard.press('Enter');
      return;
    }
    await page.keyboard.press('Tab');
  }
  throw new Error('Commande hors d’atteinte au clavier.');
};
const auDoigt: Geste = async (_page, cible) => { await cible.click(); };

async function sansDebordement(page: Page): Promise<void> {
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
}

for (const [nom, largeur, geste] of [['1280 px, au clavier', 1280, auClavier], ['360 px, au doigt', 360, auDoigt]] as const) {
  test(`les 5 étapes jusqu’à la fiche, envoi fermé (${nom})`, async ({ page }) => {
    test.setTimeout(90_000);
    await page.setViewportSize({ width: largeur, height: 800 });
    await ouvrirDemo(page, '/envoi/campagnes/nouvelle?etiquette=salon-artisans-2026', OPTIONS);
    const bouton = (n: string | RegExp) => page.getByRole('button', { name: n });
    const etape = async (n: number) => {
      await expect(page.getByRole('region', { name: `Étape ${n}` })).toBeVisible();
      await controleAxe(page);
      await sansDebordement(page);
    };

    await expect(page.getByRole('radio', { name: /salon-artisans-2026/ })).toBeChecked();
    await etape(1);
    await geste(page, bouton(/Continuer : message/));

    await expect(page.getByLabel('Message 1')).not.toHaveValue('');
    await etape(2);
    await geste(page, bouton(/Continuer : quand/));

    // Boîtes et plafond grisés, et le bouton gris dit pourquoi.
    await expect(page.getByLabel('Plafond de cette campagne')).toBeDisabled();
    await expect(page.getByRole('checkbox', { name: /camille@/ })).toBeDisabled();
    await expect(bouton(/Continuer : vérification/)).toBeDisabled();
    await expect(page.getByText('Choisissez d’abord le jour de départ, ou le départ au clic sur « Lancer ».')).toBeVisible();
    await etape(3);
    await geste(page, bouton('Demain 9:00'));
    await geste(page, bouton(/Continuer : vérification/));

    const boites = page.getByRole('listitem').filter({ hasText: 'Boîtes d’envoi prêtes' });
    await expect(boites).toContainText('À surveiller');
    await expect(boites).toContainText(/au moment du départ, l’envoi prendra une boîte active/);
    await expect(page.getByText(/Rien ne bloque/)).toBeVisible();
    await etape(4);
    await geste(page, bouton(/Continuer : lancement/));

    await expect(page.getByText('Demandez d’abord le code : il arrive par e-mail.')).toBeVisible();
    await etape(5);
    await geste(page, bouton('Envoyer le code par e-mail'));
    const code = (await page.getByTestId('code-demo').innerText()).trim();
    const champ = page.getByLabel('Code reçu par e-mail', { exact: true });
    await champ.focus();
    await page.keyboard.type(code);
    await geste(page, bouton('Valider et programmer'));
    await expect(page.getByText('Campagne programmée')).toBeVisible();
    await geste(page, page.getByRole('link', { name: 'Ouvrir la campagne pour la lancer' }));

    await expect(page.getByRole('heading', { level: 1, name: 'Campagne salon-artisans-2026' })).toBeVisible();
    await expect(page.getByTestId('bandeau-envoi-ferme')).toHaveText('Envoi réel fermé : rien ne part.');
    await expect(page.getByText(/0 personne touchée sur \d+ · 0 message envoyé/)).toBeVisible();
    await controleAxe(page);
    await sansDebordement(page);
  });
}

test('la liste des campagnes dit aussi que l’envoi est fermé, à 1280 et 360 px', async ({ page }) => {
  await ouvrirDemo(page, '/envoi/campagnes', OPTIONS);
  await expect(page.getByTestId('bandeau-envoi-ferme')).toHaveText('Envoi réel fermé : rien ne part.');
  // « 168 / 290 personnes » reste dans sa colonne, sans recouvrir « Réponses ».
  const debords = await page.getByRole('progressbar').evaluateAll((barres) => barres.map((b) => {
    const [cellule, texte] = [b.closest('[role="cell"]')!.getBoundingClientRect(), b.nextElementSibling!.getBoundingClientRect()];
    return texte.right - cellule.right;
  }));
  expect(debords.length).toBeGreaterThan(0);
  expect(Math.max(...debords)).toBeLessThanOrEqual(1);
  await controleAxe(page);
  await page.setViewportSize({ width: 360, height: 800 });
  await expect(page.getByTestId('bandeau-envoi-ferme')).toBeVisible();
  await sansDebordement(page);
  await controleAxe(page);
});
