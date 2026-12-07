import type { TokenSession } from '../types/auth';

const SESSION_STORAGE_KEY = 'exam_access_control_session';

// sessionStorage evita que dos ventanas con cuentas distintas compartan el JWT.
// localStorage provocaba que el último login reemplazara la identidad de las
// demás ventanas abiertas en el mismo navegador.
function getSessionStorage(): Storage {
  return window.sessionStorage;
}

export function getStoredSession(): TokenSession | null {
  const value = getSessionStorage().getItem(SESSION_STORAGE_KEY);
  if (!value) return null;

  try {
    const session = JSON.parse(value) as Partial<TokenSession>;
    return typeof session.token === 'string' ? session as TokenSession : null;
  } catch {
    getSessionStorage().removeItem(SESSION_STORAGE_KEY);
    return null;
  }
}

export function storeSession(session: TokenSession): void {
  getSessionStorage().setItem(SESSION_STORAGE_KEY, JSON.stringify(session));
}

export function clearStoredSession(): void {
  getSessionStorage().removeItem(SESSION_STORAGE_KEY);
}
