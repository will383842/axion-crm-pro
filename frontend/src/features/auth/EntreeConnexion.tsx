/**
 * `/login` : le formulaire s'affiche tout de suite ; la session est vérifiée à côté. Elle ne renvoie à l'accueil que si
 * elle est complète ET que rien n'est commencé : une saisie ou un envoi ne sont jamais interrompus. La vérification est
 * annulée à l'envoi du formulaire et au démontage.
 */
import { useEffect, useRef } from 'react';
import { useNavigate } from '@tanstack/react-router';
import { LoginPage } from './LoginPage';
import { sessionComplete } from './sessionComplete';

export function EntreeConnexion() {
  const navigate = useNavigate();
  const commence = useRef(false);
  const verification = useRef<AbortController | null>(null);
  const noter = () => { commence.current = true; };
  const envoyer = () => { noter(); verification.current?.abort(); };

  useEffect(() => {
    const annulation = new AbortController();
    verification.current = annulation;
    void sessionComplete(annulation.signal).then((complete) => {
      if (complete && !annulation.signal.aborted && !commence.current) void navigate({ to: '/', replace: true });
    });
    return () => { annulation.abort(); };
  }, [navigate]);

  return (
    <div className="contents" onChangeCapture={noter} onSubmitCapture={envoyer}>
      <LoginPage />
    </div>
  );
}
