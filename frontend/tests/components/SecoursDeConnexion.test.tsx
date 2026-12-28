import { describe, expect, it, vi, beforeEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import userEvent from '@testing-library/user-event';

/** Secours de connexion : après le code reçu par e-mail, l'écran impose d'inscrire un téléphone, rechargement compris. */

const mockGet = vi.fn();
const mockPost = vi.fn();
const mockNavigate = vi.fn();

vi.mock('@/lib/api', () => ({
  api: {
    get: (...a: unknown[]): unknown => mockGet(...a),
    post: (...a: unknown[]): unknown => mockPost(...a),
  },
}));
vi.mock('@tanstack/react-router', () => ({ useNavigate: () => mockNavigate, Link: ({ children }: { children: React.ReactNode }) => <a href="/2fa">{children}</a> }));
vi.mock('sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('react-i18next', () => ({ useTranslation: () => ({ t: (k: string) => k }) }));

describe('Secours de connexion', () => {
  beforeEach(() => {
    mockGet.mockReset();
    mockPost.mockReset();
    mockNavigate.mockReset();
  });

  it('le code de secours envoyé mène à l’inscription d’un téléphone', async () => {
    mockGet.mockResolvedValue({ data: { user: { totp_enabled_at: '2026-08-19T10:00:00Z', first_login_completed_at: '2026-08-19T10:00:00Z' } } });
    mockPost.mockResolvedValue({ data: { verified: true, reinscription: true } });

    const { TwoFactorPage } = await import('@/features/auth/TwoFactorPage');
    render(<TwoFactorPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Utiliser un code de secours' }));
    await userEvent.type(screen.getByLabelText('Code de secours à 10 caractères'), 'aB3dE6gH9J');
    await userEvent.click(screen.getByRole('button', { name: /auth\.twoFactor\.submit/i }));

    expect(await screen.findByRole('button', { name: /commencer/i })).toBeTruthy();
    expect(screen.getByText('Si vous perdez votre téléphone.')).toBeTruthy();
    expect(mockNavigate).not.toHaveBeenCalled();
  });

  it('après un rechargement, l’inscription reste demandée', async () => {
    mockGet.mockResolvedValue({ data: { reinscription_double_auth: true, user: { totp_enabled_at: '2026-08-19T10:00:00Z', first_login_completed_at: null } } });

    const { TwoFactorPage } = await import('@/features/auth/TwoFactorPage');
    render(<TwoFactorPage />);

    expect(await screen.findByRole('button', { name: /commencer/i })).toBeTruthy();
  });

  const inscrit = { totp_enabled_at: '2026-08-19T10:00:00Z', first_login_completed_at: null };

  it.each([
    { roles: ['owner'], atelier: true },
    { roles: ['admin'], atelier: false },
  ])('consigne de perte à l’inscription, rôle $roles', async ({ roles, atelier }) => {
    mockGet.mockResolvedValue({ data: { roles, reinscription_double_auth: true, user: inscrit } });

    const { TwoFactorPage } = await import('@/features/auth/TwoFactorPage');
    render(<TwoFactorPage />);
    await screen.findByRole('button', { name: /commencer/i });

    verifierConsigne(atelier);
  });

  it.each([
    { roles: ['owner'], atelier: true },
    { roles: ['admin'], atelier: false },
  ])('consigne de perte dans Mon compte, rôle $roles', async ({ roles, atelier }) => {
    mockGet.mockResolvedValue({ data: { roles, two_factor_method: 'totp' } });

    const { DoubleAuthentification } = await import('@/features/settings/securite/DoubleAuthentification');
    render(
      <QueryClientProvider client={new QueryClient()}>
        <DoubleAuthentification />
      </QueryClientProvider>,
    );
    await screen.findByText('Activée');

    verifierConsigne(atelier);
  });
});

function verifierConsigne(atelier: boolean) {
  const texte = document.body.textContent ?? '';
  expect(texte.includes('atelier « Secours de connexion »')).toBe(atelier);
  expect(texte.includes('GitHub')).toBe(atelier);
  expect(texte.includes('Refaites-le D’ABORD, puis lancez l’atelier.')).toBe(atelier);
  expect(texte.includes('Téléphone et codes perdus ? Prévenez votre responsable.')).toBe(!atelier);
}
