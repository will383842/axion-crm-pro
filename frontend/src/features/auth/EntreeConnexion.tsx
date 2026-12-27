/**
 * `/login` : le formulaire s'affiche tout de suite ; la session est vérifiée à côté. Elle ne renvoie à l'accueil que si
 * elle est complète ET que rien n'est commencé : une saisie ou un envoi ne sont jamais interrompus.
 */
import { useEffect, useRef } from 'react';
import { useNavigate } from '@tanstack/react-router';
import { LoginPage } from './LoginPage';
import { sessionComplete } from './sessionComplete';

export function EntreeConnexion() {
  const navigate = useNavigate();
  const commence = useRef(false);
  const noter = () => { commence.current = true; };

  useEffect(() => {
    let quitte = false;
    void sessionComplete().then((complete) => {
      if (complete && !quitte && !commence.current) void navigate({ to: '/', replace: true });
    });
    return () => { quitte = true; };
  }, [navigate]);

  return (
    <div className="contents" onChangeCapture={noter} onSubmitCapture={noter}>
      <LoginPage />
    </div>
  );
}
