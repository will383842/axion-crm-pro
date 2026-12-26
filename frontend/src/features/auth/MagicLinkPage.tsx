import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link as LinkIcon } from 'lucide-react';
import { Button, Input } from '@/components/ui';
import { AuthShell } from './LoginPage';
import { api } from '@/lib/api';
import { toast } from 'sonner';
import { EtatEnvoi, type ReponseEnvoi } from './EtatEnvoi';
import { messageErreurAuth } from './messagesErreur';

export function MagicLinkPage() {
  const { t } = useTranslation();
  const [email, setEmail] = useState('');
  const [envoi, setEnvoi] = useState<ReponseEnvoi | null>(null);
  const [loading, setLoading] = useState(false);

  async function onSubmit(e: React.FormEvent) {
    e.preventDefault();
    setLoading(true);
    try {
      setEnvoi((await api.post<ReponseEnvoi>('/auth/magic-link', { email })).data);
    } catch (err) {
      toast.error(messageErreurAuth(err, 'Le lien n’a pas pu être envoyé. Vérifiez l’adresse e-mail, puis réessayez.'));
    } finally {
      setLoading(false);
    }
  }

  return (
    <AuthShell
      title={t('auth.login.magicLink')}
      description="Recevez un lien de connexion par e-mail, sans mot de passe."
    >
      {envoi !== null ? (
        <div className="space-y-3 text-center">
          <EtatEnvoi envoi={envoi} email={email} validite="15 minutes" />
          <a
            href="/login"
            className="inline-block text-xs text-slate-500 hover:text-slate-900 hover:underline dark:text-slate-400 dark:hover:text-white"
          >
            Retour à la connexion
          </a>
        </div>
      ) : (
        <form onSubmit={(e) => void onSubmit(e)} className="space-y-4">
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">
              {t('auth.login.email')}
            </span>
            <Input
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              required
              autoComplete="email"
              placeholder="prenom.nom@exemple.com"
            />
          </label>

          <Button
            type="submit"
            variant="primary"
            full
            loading={loading}
            iconLeft={<LinkIcon className="h-3.5 w-3.5" />}
            disabled={!email}
          >
            Envoyer le lien
          </Button>

          <a
            href="/login"
            className="block text-center text-xs text-slate-500 hover:text-slate-900 hover:underline dark:text-slate-400 dark:hover:text-white"
          >
            Retour à la connexion
          </a>
        </form>
      )}
    </AuthShell>
  );
}
