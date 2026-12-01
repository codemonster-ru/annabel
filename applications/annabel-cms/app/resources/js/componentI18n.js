import { boot } from './boot.js';
import { t as translate } from './i18n.js';

const messages = {
  add: ['Add component', 'Добавить компонент'],
  add_item: ['Add item', 'Добавить элемент'],
  choose: ['Component type', 'Тип компонента'],
  conversion_exact: ['Save text changes first. This page can be converted only when its stored text fits the component limits.',
    'Сначала сохраните изменения текста. Преобразование доступно, если сохранённый текст укладывается в ограничения компонента.'],
  conversion_save: ['Save the conversion to preserve the original text. You can edit the blocks after saving.',
    'Сохраните преобразование с исходным текстом. После сохранения можно редактировать блоки.'],
  convert: ['Convert to components', 'Преобразовать в компоненты'],
  down: ['Move down', 'Переместить ниже'],
  duplicate: ['Duplicate', 'Дублировать'],
  include: ['Include {label}', 'Добавить поле «{label}»'],
  item: ['Item', 'Элемент'],
  live_warning: ['Saving changes will update the published page immediately.', 'Сохранённые изменения сразу появятся на опубликованной странице.'],
  moved: ['Moved to position {position}.', 'Новая позиция — {position}.'],
  null_value: ['Use an empty value for {label}', 'Установить пустое значение для поля «{label}»'],
  preview: ['Preview draft content', 'Предпросмотр содержимого'],
  remove: ['Remove', 'Удалить'],
  remove_confirm: ['Remove this component from the draft?', 'Удалить этот компонент из черновика?'],
  rich_add_section: ['Add section', 'Добавить раздел'],
  rich_add_text: ['Add text segment', 'Добавить фрагмент текста'],
  rich_code: ['Code', 'Код'],
  rich_codeBlock: ['Code block', 'Блок кода'],
  rich_em: ['Emphasis', 'Курсив'],
  rich_format: ['Section type', 'Тип раздела'],
  rich_h2: ['Heading 2', 'Заголовок 2'],
  rich_h3: ['Heading 3', 'Заголовок 3'],
  rich_insert: ['Insert paragraphs', 'Вставить абзацы'],
  rich_link: ['Link', 'Ссылка'],
  rich_mark: ['Text format', 'Формат текста'],
  rich_ol: ['Numbered list', 'Нумерованный список'],
  rich_p: ['Paragraph', 'Абзац'],
  rich_paste: ['Paste plain text', 'Вставить обычный текст'],
  rich_quote: ['Quote', 'Цитата'],
  rich_remove_item: ['Remove list item', 'Удалить пункт списка'],
  rich_strong: ['Strong emphasis', 'Полужирный текст'],
  rich_text: ['Text', 'Текст'],
  rich_ul: ['Bulleted list', 'Маркированный список'],
  rich_url: ['Link URL', 'Адрес ссылки'],
  structured: ['Structured content', 'Структурированное содержимое'],
  theme_plain: ['This theme displays structured pages as plain text.', 'Эта тема показывает структурированные страницы как обычный текст.'],
  unavailable: ['Structured content is unavailable.', 'Структурированное содержимое недоступно.'],
  up: ['Move up', 'Переместить выше'],
  value_error: ['Check this component value.', 'Проверьте значение поля компонента.'],
};

export function t(key, parameters = {}) {
  if (!key.startsWith('component.')) return translate(key, parameters);
  const strings = messages[key.slice(10)];
  if (!strings) return key;

  return strings[boot.interfaceLocale === 'ru' ? 1 : 0].replace(/\{([a-z]+)\}/g,
    (match, name) => String(parameters[name] ?? match));
}
