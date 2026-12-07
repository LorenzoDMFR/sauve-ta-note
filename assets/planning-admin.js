/*
 * Planning, admin mode: tap an event or an empty cell to prepare a new
 * tutoring slot. This only fills the form; the server checks everything.
 */
const form = document.getElementById('slot-form');

if (form) {
  const startInput = form.querySelector('#slot-start');
  const endInput = form.querySelector('#slot-end');
  const roomInput = form.querySelector('#slot-room');
  const origin = form.querySelector('#slot-origin');
  const duration = form.querySelector('#slot-duration');
  const warning = form.querySelector('#slot-warning');
  const fromEvent = form.querySelector('#slot-from-event');
  const pxPerHour = Number(form.dataset.pxPerHour);
  const startHour = Number(form.dataset.startHour);
  const lastMinute = 19 * 60;
  let preview = null;

  // "2026-11-26T17:00" <-> minutes since midnight, without any timezone conversion.
  const minutesOf = (value) => {
    const [h, m] = value.slice(11, 16).split(':').map(Number);
    return h * 60 + m;
  };
  const withMinutes = (value, minutes) =>
    `${value.slice(0, 11)}${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
  const format = (minutes) => `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`;

  const refresh = () => {
    if (!startInput.value || !endInput.value) {
      duration.textContent = '—';
      return;
    }
    const day = startInput.value.slice(0, 10);
    const start = minutesOf(startInput.value);
    const end = minutesOf(endInput.value);
    duration.textContent = end > start ? format(end - start) : '—';

    // Dashed preview in the right column.
    preview?.remove();
    const column = document.querySelector(`.week__col[data-day="${day}"]`);
    if (column && end > start) {
      preview = document.createElement('div');
      preview.className = 'block block--preview';
      preview.style.top = `${((start - startHour * 60) * pxPerHour) / 60}px`;
      preview.style.height = `${((end - start) * pxPerHour) / 60 - 2}px`;
      preview.textContent = 'Nouveau';
      column.appendChild(preview);
    }

    // Overlap with an existing tutoring slot? (the server refuses it anyway)
    const overlap = [...document.querySelectorAll('[data-slot-start]')].some((slot) => {
      if (slot.dataset.slotStart.slice(0, 10) !== day) return false;
      return minutesOf(slot.dataset.slotStart) < end && minutesOf(slot.dataset.slotEnd) > start;
    });
    warning.hidden = !overlap;
    warning.textContent = overlap ? 'Ce créneau chevauche un autre créneau de tutorat.' : '';
  };

  const prepare = (start, end, room, text, isFromEvent) => {
    fromEvent.value = isFromEvent ? '1' : '0';
    startInput.value = start;
    endInput.value = end;
    roomInput.value = room;
    origin.textContent = text;
    refresh();
    form.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
  };

  document.querySelectorAll('.cell').forEach((cell) => {
    cell.addEventListener('click', () => {
      const start = cell.dataset.start;
      const end = withMinutes(start, Math.min(minutesOf(start) + 60, lastMinute));
      prepare(start, end, '', 'Plage libre sélectionnée. Ajuste la durée si besoin.', false);
    });
  });

  document.querySelectorAll('button.block--course').forEach((block) => {
    block.addEventListener('click', () => {
      prepare(block.dataset.start, block.dataset.end, block.dataset.room,
        `Heure et salle reprises de l’événement « ${block.dataset.label} ». Si cet événement change de nom ou disparaît, le créneau reste.`, true);
    });
  });

  form.querySelectorAll('[data-step]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!startInput.value || !endInput.value) return;
      const start = minutesOf(startInput.value);
      const end = minutesOf(endInput.value) + Number(button.dataset.step);
      if (end - start >= 30 && end - start <= 180 && end <= lastMinute) {
        endInput.value = withMinutes(endInput.value, end);
        refresh();
      }
    });
  });

  // Hours typed by hand: the slot no longer comes from an event.
  startInput.addEventListener('change', () => { fromEvent.value = '0'; refresh(); });
  endInput.addEventListener('change', () => { fromEvent.value = '0'; refresh(); });
}
