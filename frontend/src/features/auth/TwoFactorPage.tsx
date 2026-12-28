import { useEffect, useState } from 'react';
import { Link, useNavigate } from '@tanstack/react-router';
import { useTranslation } from 'react-i18next';
import { Shield, Copy, Check } from 'lucide-react';
import { Button } from '@/components/ui';
import { AuthShell } from './LoginPage';
import { CodeEmailPage } from './CodeEmailPage';
import { api } from '@/lib/api';
import { prendreRetour } from '@/lib/arrivee-console';
import { toast } from 'sonner';

/**
 * Écran de la double authentification — les DEUX moments, pas seulement un.
 *
 * 🔴 POURQUOI CETTE PAGE A ÉTÉ RÉÉCRITE (audit 360, D22-001, S0).
 *
 * Le serveur EXIGE l'enrôlement 2FA avant tout usage : tant que
 * `first_login_completed_at` est nul, `EnforceFirstLoginSetup` répond 403 sur
 * toute route métier, et le seul endroit qui pose ce champ est
 * `TwoFactorService::confirmEnrolment()`.
 *
 * Or **aucun écran n'appelait `/auth/2fa/setup` ni `/auth/2fa/confirm`** :
 * recherche exhaustive sur `frontend/src`, zéro occurrence. Cette page ne savait
 * que saisir un code, pour un secret qu'il était **impossible de créer**. Le
 * propriétaire du CRM ne pouvait donc pas franchir sa première connexion — c'est
 * l'un des quatre verrous qui expliquent 0 session en production depuis le
 * 2026-05-17.
 *
 * La page décide maintenant elle-même où en est le compte :
 * - pas encore de 2FA  → enrôlement (clé, saisie du code, codes de secours) ;
 * - 2FA déjà active    → saisie du code, comme avant.
 *
 * Pas de QR code : aucune bibliothèque de rendu QR n'est présente dans ce dépôt,
 * et on n'en ajoute pas une au passage. Toutes les applications
 * d'authentification acceptent la saisie manuelle de la clé, et le lien
 * `otpauth://` ouvre l'application directement sur mobile.
 */

const LONGUEUR = 6;
const LONGUEUR_SECOURS = 10;

type Etape = 'chargement' | 'enrolement' | 'code-a-saisir' | 'codes-de-secours' | 'code-email';

interface ReponseMoi {
  /** Le vrai serveur l'annonce ici ; la démo, dans `user`. */
  two_factor_method?: 'email' | 'totp' | null;
  /** Entré par le secours de connexion : un téléphone reste à inscrire. */
  reinscription_double_auth?: boolean;
  user?: { totp_enabled_at?: string | null; first_login_completed_at?: string | null; two_factor_method?: 'email' | 'totp' };
}

/** Rappelé avant l’activation et sous les codes de secours. */
function SiTelephonePerdu() {
  return (
    <p className="text-xs text-slate-500 dark:text-slate-400">
      <strong>Si vous perdez votre téléphone.</strong> Gardez vos 10 codes de secours sur papier, pas dans ce téléphone. Si vous les
      perdez aussi : sur GitHub, lancez l’atelier « Secours de connexion ». Un code arrive par e-mail, à utiliser avec votre mot de
      passe. Vérifiez que vous pouvez ouvrir GitHub et vos e-mails sans ce téléphone.
    </p>
  );
}

/** La phrase du serveur (elle porte l'attente quand il y en a une), sinon celle de l'écran. */
function messageRefus(err: unknown): string {
  const r = (err as { response?: { status?: number; data?: { errors?: { code?: string[] } } } }).response;
  if (r?.status === 422) return r.data?.errors?.code?.[0] ?? 'Code incorrect ou déjà utilisé. Attendez le code suivant.';
  if (r?.status === 429) return 'Trop d’essais. Patientez quelques minutes, puis réessayez.';
  return 'Le code n’a pas pu être vérifié. Réessayez dans un instant.';
}

export function TwoFactorPage() {
  const { t } = useTranslation();
  const navigate = useNavigate();

  const [etape, setEtape] = useState<Etape>('chargement');
  const [code, setCode] = useState('');
  const [loading, setLoading] = useState(false);
  const [secret, setSecret] = useState<string | null>(null);
  const [urlOtp, setUrlOtp] = useState<string | null>(null);
  const [codesDeSecours, setCodesDeSecours] = useState<string[]>([]);
  const [copie, setCopie] = useState(false);
  const [secours, setSecours] = useState(false);
  /** Le serveur bloque le CRM tant que la première connexion n'est pas finie (`EnforceFirstLoginSetup`). `null` : pas lu. */
  const [obligatoire, setObligatoire] = useState<boolean | null>(null);

  // Où en est ce compte ? On le demande au serveur plutôt que de le deviner.
  useEffect(() => {
    let annule = false;
    api
      .get<ReponseMoi>('/auth/me')
      .then(({ data }) => {
        if (annule) return;
        if (data.user) setObligatoire(data.user.first_login_completed_at == null);
        if (data.reinscription_double_auth) {
          setObligatoire(true);
          setEtape('enrolement');
          return;
        }
        setEtape((data.two_factor_method ?? data.user?.two_factor_method) === 'email' || import.meta.env.VITE_DEMO === '1' ? 'code-email' : data.user?.totp_enabled_at ? 'code-a-saisir' : 'enrolement');
      })
      .catch(() => {
        if (!annule) setEtape('enrolement');
      });

    return () => {
      annule = true;
    };
  }, []);

  async function demarrerEnrolement() {
    setLoading(true);
    try {
      const { data } = await api.post<{ secret: string; qr_url: string }>('/auth/2fa/setup');
      setSecret(data.secret);
      setUrlOtp(data.qr_url ?? null);
    } catch {
      toast.error("L'activation n'a pas pu démarrer. Réessayez dans un instant.");
    } finally {
      setLoading(false);
    }
  }

  async function confirmerEnrolement(e: React.FormEvent) {
    e.preventDefault();
    setLoading(true);
    try {
      const { data } = await api.post<{ recovery_codes: string[] }>('/auth/2fa/confirm', { code });
      setCodesDeSecours(data.recovery_codes ?? []);
      setEtape('codes-de-secours');
      setCode('');
    } catch {
      toast.error("Code refusé. Vérifiez l'heure de votre téléphone, puis réessayez.");
    } finally {
      setLoading(false);
    }
  }

  async function verifierCode(e: React.FormEvent) {
    e.preventDefault();
    setLoading(true);
    try {
      const { data } = await api.post<{ reinscription?: boolean }>('/auth/2fa/verify', { code });
      if (data?.reinscription) {
        // Le code envoyé par e-mail a servi : inscrire un téléphone avant tout autre écran.
        setCode('');
        setSecours(false);
        setObligatoire(true);
        setEtape('enrolement');
        return;
      }
      navigate({ ...prendreRetour(), replace: true });
    } catch (err) {
      toast.error(messageRefus(err));
    } finally {
      setLoading(false);
    }
  }

  function copier(texte: string) {
    void navigator.clipboard?.writeText(texte);
    setCopie(true);
    window.setTimeout(() => setCopie(false), 2000);
  }

  const champCode = (
    <input
      inputMode="numeric"
      pattern="[0-9]*"
      maxLength={6}
      value={code}
      onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
      aria-label="Code à 6 chiffres"
      autoComplete="one-time-code"
      required
      className="w-full rounded-lg bg-white px-3 py-3 text-center text-2xl font-semibold tracking-[0.5em] text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
      placeholder="••••••"
    />
  );

  if (etape === 'chargement') {
    return (
      <AuthShell title="Double authentification" description="Un instant…">
        <p className="text-sm text-slate-500 dark:text-slate-400">Chargement…</p>
      </AuthShell>
    );
  }

  // Connexion par code reçu par e-mail (DM1-COM) : le serveur l'annonce.
  if (etape === 'code-email') return <CodeEmailPage />;

  // ── Les codes de secours : montrés UNE fois, et on le dit ──────────────────
  if (etape === 'codes-de-secours') {
    return (
      <AuthShell
        title="Vos codes de secours"
        description="Ils s'affichent une seule fois. Notez-les maintenant, ailleurs que sur cet ordinateur."
      >
        <div className="space-y-4">
          <ul className="grid grid-cols-2 gap-2 rounded-lg bg-slate-50 p-3 dark:bg-slate-900">
            {codesDeSecours.map((c) => (
              <li key={c} className="font-mono text-sm tracking-wider text-slate-800 dark:text-slate-100">
                {c}
              </li>
            ))}
          </ul>
          <p className="text-xs text-slate-500 dark:text-slate-400">
            Chacun ne sert qu&apos;une fois. Ils vous permettent d&apos;entrer si vous perdez votre
            téléphone.
          </p>
          <SiTelephonePerdu />
          <Button
            type="button"
            variant="secondary"
            full
            iconLeft={copie ? <Check className="h-3.5 w-3.5" /> : <Copy className="h-3.5 w-3.5" />}
            onClick={() => copier(codesDeSecours.join('\n'))}
          >
            {copie ? 'Copiés' : 'Copier les codes'}
          </Button>
          <Button type="button" variant="primary" full onClick={() => void navigate({ ...prendreRetour(), replace: true })}>
            J&apos;ai noté mes codes, continuer
          </Button>
        </div>
      </AuthShell>
    );
  }

  // ── L'enrôlement : ce qui n'existait nulle part ────────────────────────────
  if (etape === 'enrolement') {
    return (
      <AuthShell
        title="Activer la double authentification"
        description={`${obligatoire === null ? '' : obligatoire ? 'Elle est obligatoire pour accéder au CRM. ' : 'Un code sur votre téléphone, en plus du mot de passe. Elle est facultative. '}Comptez une minute.`}
      >
        {!secret ? (
          <div className="space-y-4">
            <p className="text-sm text-slate-600 dark:text-slate-300">
              Vous aurez besoin d&apos;une application d&apos;authentification sur votre téléphone —
              Google Authenticator, Microsoft Authenticator, 1Password ou équivalent.
            </p>
            <SiTelephonePerdu />
            <Button
              type="button"
              variant="primary"
              full
              loading={loading}
              iconLeft={<Shield className="h-3.5 w-3.5" />}
              onClick={() => void demarrerEnrolement()}
            >
              Commencer
            </Button>
          </div>
        ) : (
          <form onSubmit={(e) => void confirmerEnrolement(e)} className="space-y-4">
            <div className="space-y-2">
              <p className="text-sm text-slate-600 dark:text-slate-300">
                <span className="font-medium">1.</span> Dans votre application, ajoutez un compte par
                saisie manuelle et collez cette clé&nbsp;:
              </p>
              <div className="flex items-center gap-2">
                <code className="flex-1 break-all rounded-lg bg-slate-50 p-3 font-mono text-sm text-slate-800 dark:bg-slate-900 dark:text-slate-100">
                  {secret}
                </code>
                <Button
                  type="button"
                  variant="secondary"
                  aria-label="Copier la clé"
                  iconLeft={copie ? <Check className="h-3.5 w-3.5" /> : <Copy className="h-3.5 w-3.5" />}
                  onClick={() => copier(secret)}
                >
                  {copie ? 'Copiée' : 'Copier'}
                </Button>
              </div>
              {urlOtp ? (
                <p className="text-xs text-slate-500 dark:text-slate-400">
                  Sur mobile, ce lien ouvre directement votre application&nbsp;:{' '}
                  <a href={urlOtp} className="underline">
                    ajouter le compte
                  </a>
                </p>
              ) : null}
            </div>

            <div className="space-y-2">
              <p className="text-sm text-slate-600 dark:text-slate-300">
                <span className="font-medium">2.</span> Saisissez le code à 6 chiffres qu&apos;elle
                affiche&nbsp;:
              </p>
              {champCode}
            </div>

            <Button type="submit" variant="primary" full loading={loading} disabled={code.length !== 6}>
              Activer
            </Button>
          </form>
        )}
        {obligatoire === false ? (
          <Link to="/compte" className="mt-4 block text-center text-xs text-slate-500 hover:text-slate-900 hover:underline dark:text-slate-400 dark:hover:text-white">
            Retour à Mon compte
          </Link>
        ) : null}
      </AuthShell>
    );
  }

  function basculer() {
    setSecours((v) => !v);
    setCode('');
  }

  // ── La saisie du code, à chaque connexion ──────────────────────────────────
  return (
    <AuthShell
      title={t('auth.twoFactor.title')}
      description={secours ? 'Saisissez l’un de vos codes de secours. Chacun ne sert qu’une fois.' : 'Saisissez le code à 6 chiffres affiché par votre application d’authentification.'}
    >
      <form onSubmit={(e) => void verifierCode(e)} className="space-y-4">
        {secours ? (
          <input
            maxLength={LONGUEUR_SECOURS}
            value={code}
            onChange={(e) => setCode(e.target.value.replace(/[^A-Za-z0-9]/g, '').slice(0, LONGUEUR_SECOURS))}
            aria-label="Code de secours à 10 caractères"
            autoComplete="off"
            autoCapitalize="off"
            spellCheck={false}
            required
            className="w-full rounded-lg bg-white px-3 py-3 text-center font-mono text-xl font-semibold tracking-widest text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            placeholder="••••••••••"
          />
        ) : (
          champCode
        )}

        <Button
          type="submit"
          variant="primary"
          full
          loading={loading}
          iconLeft={<Shield className="h-3.5 w-3.5" />}
          disabled={code.length !== (secours ? LONGUEUR_SECOURS : LONGUEUR)}
        >
          {t('auth.twoFactor.submit')}
        </Button>

        <Button type="button" variant="ghost" full onClick={basculer}>
          {secours ? 'Utiliser le code de l’application' : 'Utiliser un code de secours'}
        </Button>

        <a
          href="/login"
          className="block text-center text-xs text-slate-500 hover:text-slate-900 hover:underline dark:text-slate-400 dark:hover:text-white"
        >
          Retour à la connexion
        </a>
      </form>
    </AuthShell>
  );
}
