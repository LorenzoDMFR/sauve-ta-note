/*
 * Admin pages: filter bar, sortable tables, search, chart tooltips.
 * Comfort only: every page works without JavaScript.
 */
import './styles/admin.css';

document.documentElement.classList.add('js');

// 1. Filter bar: the subject applies at once, "Dates" opens the two date fields.
for (const form of document.querySelectorAll('[data-filters]')) {
  form.querySelector('select[name="subject"]')?.addEventListener('change', () => form.requestSubmit());
  // A new class: the subject of the old class no longer applies.
  form.querySelector('select[name="class"]')?.addEventListener('change', () => {
    const subject = form.querySelector('select[name="subject"]');
    if (subject) subject.value = '';
    form.requestSubmit();
  });
  const toggle = form.querySelector('[data-dates-toggle]');
  const dates = form.querySelector('[data-dates]');
  toggle?.addEventListener('click', () => {
    const open = !dates.classList.contains('is-open');
    dates.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    if (open) dates.querySelector('input')?.focus();
  });
}

// 2. Sortable tables: <th data-sort="number|text"> ; cells may give data-value.
const cellValue = (row, index, type) => {
  const cell = row.children[index];
  const raw = cell?.dataset.value ?? cell?.textContent.trim() ?? '';
  return type === 'number' ? Number.parseFloat(raw.replace(',', '.')) || 0 : raw.toLocaleLowerCase('fr');
};
for (const table of document.querySelectorAll('table[data-sortable]')) {
  const headers = [...table.querySelectorAll('thead th')];
  headers.forEach((th, index) => {
    if (!th.dataset.sort) return;
    th.tabIndex = 0;
    const sort = () => {
      // First click: numbers biggest first, names A to Z; next clicks swap.
      const current = th.getAttribute('aria-sort');
      const ascending = current ? current === 'descending' : th.dataset.sort !== 'number';
      headers.forEach((other) => other.removeAttribute('aria-sort'));
      th.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
      const body = table.tBodies[0];
      const rows = [...body.rows].filter((row) => !row.hasAttribute('data-empty'));
      rows.sort((a, b) => {
        const x = cellValue(a, index, th.dataset.sort);
        const y = cellValue(b, index, th.dataset.sort);
        const order = typeof x === 'number' ? x - y : x.localeCompare(y, 'fr');
        return ascending ? order : -order;
      });
      body.append(...rows);
    };
    th.addEventListener('click', sort);
    th.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        sort();
      }
    });
  });
}

// 3. Search in a table: <input data-table-search="#id">
const plain = (text) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
for (const input of document.querySelectorAll('[data-table-search]')) {
  const table = document.querySelector(input.dataset.tableSearch);
  const empty = document.querySelector(`${input.dataset.tableSearch}-none`);
  if (!table) continue;
  input.addEventListener('input', () => {
    const query = plain(input.value.trim());
    let shown = 0;
    for (const row of table.tBodies[0].rows) {
      if (row.hasAttribute('data-empty')) continue;
      const match = query === '' || plain(row.textContent).includes(query);
      row.hidden = !match;
      if (match) shown++;
    }
    if (empty) empty.hidden = shown > 0;
  });
}

// 4. Chart tooltips: <g data-tip="…"> inside .st-chart, on hover and on keyboard focus.
for (const chart of document.querySelectorAll('.st-chart')) {
  const tip = document.createElement('div');
  tip.className = 'st-tip';
  tip.hidden = true;
  tip.setAttribute('role', 'status');
  chart.append(tip);
  const show = (group) => {
    const box = (group.querySelector('.col') ?? group.querySelector('.hit')).getBoundingClientRect();
    const frame = chart.getBoundingClientRect();
    tip.textContent = group.dataset.tip;
    tip.hidden = false;
    // Centered on the column, but kept inside the card.
    const half = tip.offsetWidth / 2;
    const center = box.left - frame.left + box.width / 2;
    tip.style.left = `${Math.min(Math.max(center, half), frame.width - half)}px`;
    tip.style.top = `${box.top - frame.top}px`;
  };
  for (const group of chart.querySelectorAll('g[data-tip]')) {
    group.addEventListener('mouseenter', () => show(group));
    group.addEventListener('focus', () => show(group));
    group.addEventListener('mouseleave', () => { tip.hidden = true; });
    group.addEventListener('blur', () => { tip.hidden = true; });
  }
}
