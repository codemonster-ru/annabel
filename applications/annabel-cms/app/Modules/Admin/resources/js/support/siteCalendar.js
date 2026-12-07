export function scheduleValue(value, storedValue, originalWall) {
  if (storedValue && (originalWall == null || value === originalWall)) {
    const instant = new Date(storedValue);
    if (Number.isFinite(instant.getTime())) return instant.toISOString();
  }

  return value;
}
