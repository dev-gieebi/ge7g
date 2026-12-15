/**
 * Copie de secours d'un inventaire en cours de saisie, dans le navigateur.
 * Écrite à chaque frappe, effacée dès que le serveur a reçu la saisie : si
 * l'ordinateur s'éteint ou si la connexion tombe avant l'envoi, la saisie
 * est reprise au retour puis envoyée. `cible` = id de l'inventaire, ou
 * « nouveau » tant qu'il n'existe pas encore sur le serveur.
 */
export interface SecoursInventaire {
  comptes: Record<number, string>;
  notes: string;
  majLe: string;
}

const cle = (userId: number, cible: string) => `ge7.inventaire.${userId}.${cible}`;

export function lireSecours(userId: number, cible: string): SecoursInventaire | null {
  try {
    const brut = localStorage.getItem(cle(userId, cible));
    return brut ? (JSON.parse(brut) as SecoursInventaire) : null;
  } catch {
    return null;
  }
}

export function ecrireSecours(userId: number, cible: string, s: Omit<SecoursInventaire, "majLe">) {
  try {
    localStorage.setItem(cle(userId, cible), JSON.stringify({ ...s, majLe: new Date().toISOString() }));
  } catch {
    /* stockage plein ou bloqué : seule la sauvegarde serveur reste */
  }
}

export function effacerSecours(userId: number, cible: string) {
  try {
    localStorage.removeItem(cle(userId, cible));
  } catch {
    /* rien à faire */
  }
}
