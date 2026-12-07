/** "PRIMER PARCIAL" -> "Primer Parcial" */
export function formatExamType(value: string): string {
  return value
    .toLowerCase()
    .split(/\s+/)
    .filter(Boolean)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
    .join(' ');
}

/** "08:00:00" -> "08:00" */
export function formatTime(value: string): string {
  return value ? value.slice(0, 5) : '-';
}


/** "PRIMER PARCIAL" -> "PP", "EXAMEN DE MESA" -> "EM" */
export function abbreviateExamType(value: string): string {
  return value
    .split(/\s+/)
    .filter((word) => word.length > 0 && word.toLowerCase() !== 'de')
    .map((word) => word.charAt(0).toUpperCase())
    .join('');
}

/** Convierte el timestamp UTC del backend a la hora local de Bolivia. */
export function formatCheckInTime(value: string | null): string {
  if (!value) return '-';

  const normalized = value.includes('T')
    ? value
    : value.replace(' ', 'T');
  const hasTimezone = /(?:Z|[+-]\d{2}:?\d{2})$/.test(normalized);
  const date = new Date(hasTimezone ? normalized : `${normalized}Z`);

  if (Number.isNaN(date.getTime())) {
    const match = value.match(/(\d{2}:\d{2})/);
    return match ? match[1] : value;
  }

  return new Intl.DateTimeFormat('es-BO', {
    timeZone: 'America/La_Paz',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).format(date);
}
