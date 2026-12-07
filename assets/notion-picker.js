/*
 * Notion pickers (booking a tutor, session report) and notion lists:
 * search, live count, limit, duplicate hints.
 * Comfort only: without JavaScript the pages work the same, and the server
 * checks everything anyway (see App\Entity\Notion::normalize).
 */

// Same key as the server: no accents, lower case, no small words, no plural, words sorted.
const STOP_WORDS = new Set(['le', 'la', 'les', 'l', 'un', 'une', 'des', 'du', 'de', 'd', 'et', 'a', 'au', 'aux', 'en', 'sur', 'pour', 'avec', 'the', 'of', 'and']);
const normalize = (text) => {
  const words = text.normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/œ/g, 'oe').replace(/æ/g, 'ae')
    .toLowerCase().split(/[^a-z0-9]+/).filter(Boolean);
  let kept = [];
  for (let word of words) {
    if (STOP_WORDS.has(word)) continue;
    if (word.length > 3 && /[sx]$/.test(word)) word = word.slice(0, -1);
    if (!kept.includes(word)) kept.push(word);
  }
  if (kept.length === 0) kept = [...new Set(words)];
  return kept.sort().join(' ');
};
const plain = (text) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

const list = document.querySelector('[data-notion-list]');
const items = list ? [...list.querySelectorAll('[data-key]')] : [];
const nameOf = (item) => (item.querySelector('[data-notion-name]') ?? item).textContent.trim();

// 1. Search in the list
const filter = document.querySelector('[data-notion-filter]');
const noResult = document.querySelector('[data-filter-empty]');
if (filter) {
  filter.addEventListener('input', () => {
    const query = plain(filter.value);
    let shown = 0;
    for (const item of items) {
      const match = query === '' || plain(nameOf(item)).includes(query) || item.querySelector('input:checked');
      item.hidden = !match;
      if (match) shown++;
    }
    if (noResult) noResult.hidden = shown > 0;
  });
  // Enter in the search field must not send the form.
  filter.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') event.preventDefault();
  });
}

// 2. Number of checked notions, optional limit, message required when nothing is checked
const counter = document.querySelector('[data-notion-count]');
const max = Number(list?.dataset.notionMax ?? 0);
const fallback = document.querySelector('[data-message-fallback]');
const fallbackLabel = document.querySelector('[data-message-label]');
const updateCount = () => {
  const boxes = list ? [...list.querySelectorAll('input[type="checkbox"]')] : [];
  const n = boxes.filter((box) => box.checked).length;
  if (counter) counter.textContent = max ? `${n} / ${max}` : `${n} cochée${n > 1 ? 's' : ''}`;
  if (max) {
    for (const box of boxes) {
      box.disabled = !box.checked && n >= max;
      box.closest('label')?.classList.toggle('chip--disabled', box.disabled);
    }
  }
  if (fallback) {
    fallback.required = n === 0;
    if (fallbackLabel) fallbackLabel.textContent = n === 0 ? 'obligatoire sans notion cochée' : 'facultatif';
  }
};
list?.addEventListener('change', updateCount);
updateCount();

// 3. While typing a new notion, show the ones that already exist
const input = document.querySelector('[data-notion-new]');
const hint = document.querySelector('[data-notion-hint]');
if (input && hint) {
  const listMode = hint.dataset.hintMode === 'list';
  const render = () => {
    const key = normalize(input.value);
    hint.replaceChildren();
    if (input.value.trim().length < 2 || key === '') {
      hint.hidden = true;
      return;
    }
    const words = key.split(' ');
    const exact = items.filter((item) => item.dataset.key === key);
    const close = items.filter((item) => {
      if (item.dataset.key === key) return false;
      const other = item.dataset.key.split(' ');
      return words.every((w) => other.includes(w)) || other.every((w) => words.includes(w))
        || other.some((w) => w.length >= 4 && words.some((v) => v.length >= 4 && (w.startsWith(v) || v.startsWith(w))));
    }).slice(0, 4);
    const found = exact.length ? exact : close;
    if (found.length === 0) {
      hint.hidden = true;
      return;
    }

    const title = document.createElement('p');
    title.className = 'small';
    title.textContent = exact.length ? 'Elle existe déjà :' : 'Déjà dans la liste, c’est peut-être la même :';
    hint.append(title);
    const chips = document.createElement('div');
    chips.className = 'chips';
    for (const item of found) {
      const checkbox = item.querySelector('input[type="checkbox"]');
      if (listMode || !checkbox) {
        const tag = document.createElement('span');
        tag.className = 'chip chip--static';
        tag.textContent = nameOf(item);
        chips.append(tag);
        continue;
      }
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'chip';
      button.textContent = checkbox.checked ? `${nameOf(item)} (déjà cochée)` : `Cocher « ${nameOf(item)} »`;
      button.addEventListener('click', () => {
        checkbox.checked = true;
        item.hidden = false;
        updateCount();
        input.value = '';
        render();
        item.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      });
      chips.append(button);
    }
    hint.append(chips);
    hint.hidden = false;
  };
  input.addEventListener('input', render);
}
