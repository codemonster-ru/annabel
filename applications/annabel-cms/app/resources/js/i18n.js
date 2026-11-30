import { catalog } from './catalog.js';

const boot = globalThis.window?.__ANNABEL_CMS_ADMIN__ ?? globalThis.window?.__ANNABEL_CMS_SETUP__;
export const locale = boot?.interfaceLocale === 'ru' ? 'ru' : 'en';
const language = locale === 'ru' ? 1 : 0;
const keysByEnglish = new Map(Object.entries(catalog).map(([key, messages]) => [messages[0], key]));
const numbers = new Intl.NumberFormat(locale);
const dates = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' });

export function t(key, values = {}) {
  const message = catalog[key];
  return (message?.[language] ?? message?.[0] ?? key).replace(/\{([a-z_]+)\}/g, (_, name) => String(values[name] ?? ''));
}

export function translateLabel(value) {
  const key = keysByEnglish.get(value);
  return key ? t(key) : value;
}

export function translateError(value) {
  if (typeof value !== 'string') return '';
  const key = keysByEnglish.get(value);
  if (key || locale === 'en') return key ? t(key) : value;
  if (/ field is required\.$/.test(value)) return t('validation.required');
  if (/ confirmation does not match\.$| field must match /.test(value)) return t('validation.confirmation');
  if (/ field must be a valid email address\.$/.test(value)) return t('validation.email');
  const limit = value.match(/ field must (be at least|not be greater than) (\d+)\.$/);
  if (limit) return t(limit[1] === 'be at least' ? 'validation.min' : 'validation.max', { limit: numbers.format(Number(limit[2])) });
  if (/ field must be an integer\.$/.test(value)) return t('validation.integer');
  if (/ field must /.test(value)) return t('validation.invalid');
  return t('validation.invalid');
}

export function formatNumber(value) {
  return numbers.format(value);
}

export function formatInstant(value) {
  const date = new Date(value);
  return value && !Number.isNaN(date.getTime()) ? dates.format(date) : '—';
}
