export function initialValue(field, useDefault = true) {
  if (useDefault && Object.hasOwn(field, 'default')) return copyValue(field.default);
  if (field.type === 'boolean') return false;
  if (field.type === 'enum') return field.values[0];
  if (field.type === 'object') return initialObject(field.fields);
  if (field.type === 'list') return Array.from({ length: field.minItems ?? 0 }, () => initialValue(field.item));
  if (field.type === 'richText') return { nodes: [] };
  if (field.type === 'color') return '#000000';
  return '';
}

export function initialObject(fields) {
  return Object.fromEntries(fields.filter((field) => field.required || Object.hasOwn(field, 'default'))
    .map((field) => [field.key, initialValue(field)]));
}

export function copyValue(value) {
  return JSON.parse(JSON.stringify(value));
}

export function move(items, index, direction) {
  const target = index + direction;
  if (target >= 0 && target < items.length) [items[index], items[target]] = [items[target], items[index]];
}
