/** Date (AAAA-MM-JJ) ou horodatage ISO vers un objet Date affichable. */
export function toDate(v: string): Date {
  return new Date(v.length === 10 ? `${v}T00:00:00` : v);
}
