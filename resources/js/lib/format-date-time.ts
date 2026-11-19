export function formatDateTime(iso: string, timeZone: string): string {
    try {
        return new Intl.DateTimeFormat(undefined, {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone,
        }).format(new Date(iso));
    } catch {
        return iso;
    }
}
