/*
 * Main JavaScript file (loaded on every page through the importmap).
 * The site works without JavaScript; this only adds comfort and a bit of fun.
 */
import './styles/app.css';

const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// Menus that apply as soon as a choice is made: <select data-autosubmit>
document.addEventListener('change', (event) => {
  const field = event.target;
  if (field instanceof HTMLSelectElement && field.hasAttribute('data-autosubmit')) {
    field.form?.requestSubmit();
  }
});

// Ask for confirmation before sensitive actions: <form data-confirm="Sure?">
document.addEventListener('submit', (event) => {
  const form = event.target;
  if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
    event.preventDefault();
  }
});

// Wrong login code: the field is marked invalid (screen readers) and shakes (eyes).
const codeInput = document.getElementById('code');
if (codeInput && document.querySelector('.flash--error')) {
  codeInput.setAttribute('aria-invalid', 'true');
  codeInput.focus();
  if (!reduceMotion) {
    codeInput.classList.add('shake');
    codeInput.addEventListener('animationend', () => codeInput.classList.remove('shake'), { once: true });
  }
}

// A request sent or accepted: a short burst of confetti in the brand colors.
if (document.querySelector('[data-confetti]') && !reduceMotion) {
  const canvas = document.createElement('canvas');
  canvas.className = 'confetti';
  canvas.setAttribute('aria-hidden', 'true');
  document.body.appendChild(canvas);
  const ctx = canvas.getContext('2d');
  const scale = window.devicePixelRatio || 1;
  canvas.width = window.innerWidth * scale;
  canvas.height = window.innerHeight * scale;
  ctx.scale(scale, scale);

  const colors = ['#2747c9', '#f28b66', '#16181d', '#f5b83d', '#17603c'];
  // The burst starts from the success message.
  const origin = document.querySelector('.flashes')?.getBoundingClientRect();
  const pieces = Array.from({ length: 90 }, () => ({
    x: window.innerWidth / 2 + (Math.random() - 0.5) * 120,
    y: origin ? origin.bottom : window.innerHeight * 0.35,
    vx: (Math.random() - 0.5) * 9,
    vy: -Math.random() * 9 - 4,
    size: 5 + Math.random() * 5,
    angle: Math.random() * Math.PI,
    spin: (Math.random() - 0.5) * 0.3,
    color: colors[Math.floor(Math.random() * colors.length)],
  }));

  const start = performance.now();
  const frame = (now) => {
    const t = now - start;
    ctx.clearRect(0, 0, window.innerWidth, window.innerHeight);
    for (const p of pieces) {
      p.vy += 0.25;
      p.x += p.vx;
      p.y += p.vy;
      p.angle += p.spin;
      ctx.save();
      ctx.globalAlpha = Math.max(0, 1 - t / 1800);
      ctx.translate(p.x, p.y);
      ctx.rotate(p.angle);
      ctx.fillStyle = p.color;
      ctx.fillRect(-p.size / 2, -p.size / 4, p.size, p.size / 2);
      ctx.restore();
    }
    if (t < 1800) {
      requestAnimationFrame(frame);
    } else {
      canvas.remove();
    }
  };
  requestAnimationFrame(frame);
}
