export function createSiteCalendar(settings) {
  if (!settings?.timezone) return null;

  let formatter;
  try {
    formatter = new Intl.DateTimeFormat('en-GB', {
      timeZone: settings.timezone,
      calendar: 'gregory',
      numberingSystem: 'latn',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    });
  } catch (error) {
    if (error instanceof RangeError) return null;
    throw error;
  }

  function parts(value) {
    if (value == null || value === '') return null;

    const instant = new Date(value);
    if (!Number.isFinite(instant.getTime())) return null;

    return Object.fromEntries(formatter.formatToParts(instant).map(({ type, value }) => [type, value]));
  }

  function toInput(value) {
    const date = parts(value);
    return date ? `${date.year.padStart(4, '0')}-${date.month}-${date.day}T${date.hour}:${date.minute}` : '';
  }

  function display(value) {
    const date = parts(value);
    if (!date) return '—';

    const { day, month, hour, minute } = date;
    const year = date.year.padStart(4, '0');
    let formattedDate;
    switch (settings.date_format) {
      case 'd.m.Y': formattedDate = `${day}.${month}.${year}`; break;
      case 'd/m/Y': formattedDate = `${day}/${month}/${year}`; break;
      case 'm/d/Y': formattedDate = `${month}/${day}/${year}`; break;
      default: formattedDate = `${year}-${month}-${day}`;
    }
    const formattedTime = settings.time_format === 'g:i A'
      ? `${Number(hour) % 12 || 12}:${minute} ${Number(hour) < 12 ? 'AM' : 'PM'}`
      : `${hour}:${minute}`;

    return `${formattedDate} ${formattedTime}`;
  }

  return { timezone: settings.timezone, toInput, display };
}

export function scheduleValue(value, storedValue, calendar) {
  // Keep the original instant when the minute stayed the same or time zone data could not be loaded.
  if (storedValue && (!calendar || (value && calendar.toInput(storedValue) === value))) {
    const instant = new Date(storedValue);
    if (Number.isFinite(instant.getTime())) return instant.toISOString();
  }

  return value;
}
