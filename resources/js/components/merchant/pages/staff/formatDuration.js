export default function formatDuration(seconds) {
  if (seconds == null) return '—';

  const hours = Math.floor(seconds / 3600);
  const minutes = Math.floor(seconds / 60) % 60;
  const remainder = seconds % 60;
  const elapsed = `${minutes}m ${remainder}s`;
  return hours ? `${hours}h ${elapsed}` : elapsed;
}
