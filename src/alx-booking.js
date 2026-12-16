/*!
 * alx-booking — widget de prise de rendez-vous, thémable par client.
 *
 *   <script type="module" src="src/alx-booking.js"></script>
 *   <alx-booking client="alxcomm"></alx-booking>          → charge clients/alxcomm.json
 *   <alx-booking src="/chemin/config.json"></alx-booking>  → config explicite
 *   el.config = { ... }                                    → config en JS
 *
 * Le style vient du bloc "theme" de la config (variables CSS --ab-*),
 * et peut être surchargé depuis la page hôte :  alx-booking { --ab-accent: #e63946 }
 * ou plus finement avec ::part(card | option | day | slot | field | submit …).
 */

const BASE = new URL('../clients/', import.meta.url);

/* ---------- valeurs par défaut ---------- */
const DEFAULT_THEME = {
  font: "system-ui, -apple-system, 'Segoe UI', sans-serif",
  headingFont: 'inherit',
  ink: '#161C27',
  muted: '#45505F',
  faint: '#A3ACB9',
  surface: '#FFFFFF',
  line: '#E7ECEE',
  fieldLine: '#D5DBE1',
  accent: '#2F5BEA',
  accentInk: '#1E3FB8',
  accentSoft: '#E8EEFD',
  onAccent: '#FFFFFF',
  accentDisabled: '#A9B9F2',
  focusRing: 'rgba(47,91,234,.22)',
  radius: '24px',
  optionRadius: '14px',
  fieldRadius: '12px',
  pillRadius: '999px',
  dayRadius: '50%',
  shadow: '0 30px 60px -40px rgba(19,23,32,.4)',
  padding: '32px',
  labelTracking: '.08em',
  labelTransform: 'uppercase',
};

const DEFAULT_TEXTS = {
  step1: '1. Le rendez-vous',
  place: 'Le lieu',
  step2: '2. La date',
  step3: "3. L'horaire",
  pickDateFirst: "Choisissez d'abord une date dans le calendrier.",
  noSlot: 'Plus aucun créneau ce jour-là.',
  name: 'Prénom et nom',
  email: 'E-mail',
  phone: 'Téléphone',
  message: 'Message (facultatif)',
  privacy: 'Vos coordonnées servent uniquement à organiser ce rendez-vous.',
  privacyLink: 'Politique de confidentialité',
  submit: 'Envoyer la demande',
  sending: 'Envoi…',
  available: 'disponible',
  selected: 'sélectionné',
  prevMonth: 'Mois précédent',
  nextMonth: 'Mois suivant',
  sentTitle: 'Demande envoyée',
  sentBody: "{recap} — le créneau est bloqué pour vous. Vous recevez un accusé de réception, puis la confirmation avec l'invitation agenda dès validation.",
  again: 'Choisir un autre créneau',
  error: "L'envoi a échoué. Réessayez ou contactez-nous directement.",
};

const DEFAULT_AVAILABILITY = {
  weekdays: [1, 2, 3, 4, 5],        // 0 = dimanche
  minDelayDays: 2,
  horizonMonths: 3,
  slots: ['09:00', '10:30', '14:00', '15:30', '17:00'],
  slotsByWeekday: {},               // { "3": ["09:00","10:30"] } → mercredi matin seulement
  closed: [],                       // ["2026-12-24", "2026-12-26/2027-01-02"]
  busy: {},                         // { "2026-12-18": ["10:30"] } créneaux déjà pris
};

/* ---------- utilitaires ---------- */
const kebab = (s) => s.replace(/[A-Z]/g, (m) => '-' + m.toLowerCase());
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const pad = (n) => String(n).padStart(2, '0');
const isoDay = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; // date locale, pas d'UTC
const fromIso = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
const fontsLoaded = new Set();

function inClosed(key, closed) {
  return closed.some((c) => {
    const [a, b] = c.split('/');
    return b ? key >= a && key <= b : key === a;
  });
}

/* ---------- styles (tout passe par les variables --ab-*) ---------- */
const CSS = /* css */ `
:host{display:block;container-type:inline-size;font-family:var(--ab-font);color:var(--ab-ink);-webkit-font-smoothing:antialiased}
*,*::before,*::after{box-sizing:border-box}
button,input,textarea{font:inherit;color:inherit}
:focus-visible{outline:3px solid var(--ab-accent);outline-offset:3px}

.card{background:var(--ab-line);border:1px solid var(--ab-line);border-radius:var(--ab-radius);box-shadow:var(--ab-shadow);
  display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1px;overflow:hidden}
.card.enter{animation:ab-in .5s cubic-bezier(.2,.7,.2,1) both}
.col{background:var(--ab-surface);padding:var(--ab-padding);display:flex;flex-direction:column;gap:10px;min-width:0}
@container (max-width:900px){.card{grid-template-columns:1fr}.col{padding:calc(var(--ab-padding)*.75)}}

h3{margin:0 0 8px;font-family:var(--ab-heading-font);font-size:13px;font-weight:700;letter-spacing:var(--ab-label-tracking);text-transform:var(--ab-label-transform);color:var(--ab-accent)}
h3.sub{margin-top:18px;color:var(--ab-muted)}

.opt{text-align:left;cursor:pointer;border-radius:var(--ab-option-radius);padding:14px 16px;border:1.5px solid var(--ab-line);background:var(--ab-surface)}
.opt b{display:block;font-weight:600}
.opt small{display:block;font-size:14px;color:var(--ab-muted);margin-top:2px}
.opt[aria-pressed=true]{border-color:var(--ab-accent);background:var(--ab-accent-soft)}

.pills{display:flex;flex-wrap:wrap;gap:8px}
.pill{font-size:14px;font-weight:600;cursor:pointer;border-radius:var(--ab-pill-radius);padding:11px 16px;min-height:44px;border:1.5px solid var(--ab-line);background:var(--ab-surface)}
.pill[aria-pressed=true]{border-color:var(--ab-accent);background:var(--ab-accent);color:var(--ab-on-accent)}

.opt,.pill,.day,.slot,.send{transition:background .18s,border-color .18s,color .18s,transform .18s cubic-bezier(.2,.7,.2,1),box-shadow .18s}
.opt:hover,.pill:hover,.slot:hover{border-color:var(--ab-accent)}
.opt:active,.pill:active,.slot:active,.day:active{transform:scale(.97)}

.nav{display:flex;align-items:center;justify-content:space-between;margin:6px 0 12px}
.nav p{margin:0;font-family:var(--ab-heading-font);font-weight:700;font-size:20px;text-transform:capitalize}
.arrow{width:44px;height:44px;border-radius:50%;border:1px solid var(--ab-line);background:var(--ab-surface);cursor:pointer;display:grid;place-items:center;color:var(--ab-ink)}
.arrow:hover:not(:disabled){border-color:var(--ab-accent);color:var(--ab-accent)}
.arrow:disabled{opacity:.35;cursor:default}
.dow,.grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));text-align:center}
.dow{font-size:12px;color:var(--ab-muted);margin-bottom:6px}
.grid{gap:4px}
.grid span{aspect-ratio:1;display:grid;place-items:center;font-size:14px;color:var(--ab-faint)}
.day{font-weight:600;font-size:14px;aspect-ratio:1;min-height:40px;border-radius:var(--ab-day-radius);cursor:pointer;border:0;background:var(--ab-accent-soft);color:var(--ab-accent-ink)}
.day:hover{transform:scale(1.08)}
.day[aria-pressed=true]{background:var(--ab-accent);color:var(--ab-on-accent);box-shadow:0 8px 18px -8px var(--ab-accent)}
.legend{margin:14px 0 0;font-size:13px;color:var(--ab-muted);display:flex;gap:14px;flex-wrap:wrap}
.legend span{display:flex;gap:6px;align-items:center}
.legend i{width:10px;height:10px;border-radius:50%;background:var(--ab-accent-soft)}
.legend i.on{background:var(--ab-accent)}

.hint{margin:0;color:var(--ab-muted);font-size:15px}
.daylabel{margin:0;font-weight:600}.daylabel::first-letter{text-transform:uppercase}
.slots{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.slots.enter{animation:ab-pop .3s cubic-bezier(.2,.7,.2,1) both}
.slot{font-weight:600;font-size:14px;min-height:44px;border-radius:var(--ab-field-radius);cursor:pointer;border:1.5px solid var(--ab-line);background:var(--ab-surface)}
.slot[aria-pressed=true]{border-color:var(--ab-accent);background:var(--ab-accent);color:var(--ab-on-accent)}

.fields{display:flex;flex-direction:column;gap:10px;margin-top:6px}
label{font-size:14px;font-weight:600;display:flex;flex-direction:column;gap:6px}
.field{padding:12px 14px;border:1px solid var(--ab-field-line);border-radius:var(--ab-field-radius);background:var(--ab-surface);transition:border-color .18s,box-shadow .18s}
textarea.field{resize:vertical;min-height:80px}
.field:focus{outline:none;border-color:var(--ab-accent);box-shadow:0 0 0 3px var(--ab-focus-ring)}
.legal{margin:0;font-size:12px;color:var(--ab-muted);line-height:1.5}
.legal a{color:var(--ab-accent)}
.err{margin:0;font-size:13px;color:#C0392B}
.send{font-weight:700;background:var(--ab-accent);color:var(--ab-on-accent);border:0;border-radius:var(--ab-pill-radius);padding:16px;cursor:pointer;margin-top:auto}
.send:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 14px 28px -14px var(--ab-accent)}
.send:disabled{background:var(--ab-accent-disabled);cursor:not-allowed}

.done{background:var(--ab-surface);border:1px solid var(--ab-line);border-radius:var(--ab-radius);padding:56px 40px;text-align:center;box-shadow:var(--ab-shadow);animation:ab-pop .35s cubic-bezier(.2,.7,.2,1) both}
.done .tick{width:64px;height:64px;border-radius:50%;background:var(--ab-accent-soft);display:inline-grid;place-items:center;color:var(--ab-accent)}
.done .tick path{stroke-dasharray:24;stroke-dashoffset:24;animation:ab-draw .5s .2s ease-out forwards}
.done h3{margin:20px 0 10px;font-size:32px;font-weight:800;letter-spacing:-.01em;text-transform:none;color:var(--ab-ink)}
.done p{margin:0 auto;max-width:520px;color:var(--ab-muted);line-height:1.6}
.again{margin-top:28px;font-weight:600;background:none;border:1px solid var(--ab-line);padding:13px 22px;border-radius:var(--ab-pill-radius);cursor:pointer}
.again:hover{border-color:var(--ab-accent)}

.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
@keyframes ab-in{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
@keyframes ab-pop{from{opacity:0;transform:scale(.96)}to{opacity:1;transform:none}}
@keyframes ab-draw{to{stroke-dashoffset:0}}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}.done .tick path{stroke-dashoffset:0}}
`;

const ICON_PREV = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>';
const ICON_NEXT = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
const ICON_TICK = '<svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L20 7"/></svg>';

class AlxBooking extends HTMLElement {
  static observedAttributes = ['client', 'src'];

  constructor() {
    super();
    this.attachShadow({ mode: 'open' });
    this._cfg = null;
    this._state = { service: null, place: null, m: 0, day: null, slot: null, sent: false, sending: false, error: false, recap: '' };
    this._shadowStyle = document.createElement('style');
    this._shadowStyle.textContent = CSS;
    this._extra = document.createElement('style');
    this._root = document.createElement('div');
    this.shadowRoot.append(this._shadowStyle, this._extra, this._root);
    this._root.addEventListener('click', (e) => this._onClick(e));
    this._root.addEventListener('input', () => this._syncSubmit());
    this._root.addEventListener('submit', (e) => this._onSubmit(e));
  }

  connectedCallback() { if (!this._cfg) this._load(); }
  attributeChangedCallback(_n, a, b) { if (a !== b && this.isConnected) this._load(); }

  /** Config passée directement en JS (prioritaire sur client/src). */
  set config(cfg) { this._apply(cfg); }
  get config() { return this._cfg; }

  async _load() {
    const src = this.getAttribute('src') || (this.getAttribute('client') && new URL(`${this.getAttribute('client')}.json`, BASE).href);
    if (!src) return this._apply({});
    try {
      const res = await fetch(src);
      if (!res.ok) throw new Error(res.status);
      this._apply(await res.json());
    } catch (err) {
      console.warn('[alx-booking] config introuvable :', src, err);
      this._apply({});
    }
  }

  _apply(raw) {
    const cfg = {
      locale: 'fr-FR',
      ...raw,
      theme: { ...DEFAULT_THEME, ...raw.theme },
      texts: { ...DEFAULT_TEXTS, ...raw.texts },
      availability: { ...DEFAULT_AVAILABILITY, ...raw.availability },
      services: raw.services?.length ? raw.services : [{ id: 'rdv', label: 'Rendez-vous', detail: '30 min' }],
      places: raw.places ?? [{ id: 'visio', label: 'Visio' }, { id: 'tel', label: 'Téléphone' }],
      fields: { phone: true, message: false, ...raw.fields },
    };
    this._cfg = cfg;

    // Thème → variables CSS sur :host (la page hôte peut toujours les surcharger).
    const vars = Object.entries(cfg.theme).map(([k, v]) => `--ab-${kebab(k)}:${v};`).join('');
    this._extra.textContent = `:host{${vars}}\n${cfg.css ?? ''}`;
    this.dataset.client = cfg.id ?? '';
    this._loadFonts(cfg.fonts);

    const s = this._state;
    s.service = cfg.services[0].id;
    s.place = cfg.places[0]?.id ?? null;
    Object.assign(s, { m: 0, day: null, slot: null, sent: false, sending: false, error: false });
    this._enter = true;
    this._render();
  }

  /** @font-face doit vivre dans le document pour être visible dans le shadow DOM. */
  _loadFonts(fonts = []) {
    for (const f of fonts) {
      const key = f.href || `${f.family}|${f.src}|${f.weight}|${f.style}`;
      if (fontsLoaded.has(key)) continue;
      fontsLoaded.add(key);
      if (f.href) {
        const link = Object.assign(document.createElement('link'), { rel: 'stylesheet', href: f.href });
        document.head.append(link);
      } else {
        const st = document.createElement('style');
        st.textContent = `@font-face{font-family:'${f.family}';src:url(${new URL(f.src, BASE).href}) format('woff2');font-weight:${f.weight ?? '400'};font-style:${f.style ?? 'normal'};font-display:swap}`;
        document.head.append(st);
      }
    }
  }

  /* ---------- disponibilités ---------- */
  _bounds() {
    const a = this._cfg.availability, now = new Date();
    const min = new Date(now.getFullYear(), now.getMonth(), now.getDate() + a.minDelayDays);
    const max = new Date(now.getFullYear(), now.getMonth() + a.horizonMonths + 1, 1);
    return { now, min, max };
  }

  _slotsFor(key) {
    const a = this._cfg.availability, svc = this._service();
    const wd = fromIso(key).getDay();
    const base = svc?.slots ?? a.slotsByWeekday[wd] ?? a.slots;
    const busy = a.busy[key] ?? [];
    return base.filter((h) => !busy.includes(h));
  }

  _isOpen(dt) {
    const a = this._cfg.availability, { min, max } = this._bounds(), key = isoDay(dt);
    return a.weekdays.includes(dt.getDay()) && dt >= min && dt < max && !inClosed(key, a.closed) && this._slotsFor(key).length > 0;
  }

  _service() { return this._cfg.services.find((x) => x.id === this._state.service); }

  /* ---------- rendu ---------- */
  _render() {
    const c = this._cfg, s = this._state;
    if (!c) return;
    const t = c.texts;
    if (s.sent) {
      this._root.innerHTML = `
        <div class="done" role="status" part="done">
          <span class="tick">${ICON_TICK}</span>
          <h3>${esc(t.sentTitle)}</h3>
          <p>${esc(t.sentBody).replace('{recap}', esc(s.recap))}</p>
          <button type="button" class="again" data-act="again">${esc(t.again)}</button>
        </div>`;
      return;
    }

    const loc = c.locale;
    const { now, max } = this._bounds();
    const first = new Date(now.getFullYear(), now.getMonth() + s.m, 1);
    const lead = (first.getDay() + 6) % 7;
    const nDays = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
    const monthLabel = first.toLocaleDateString(loc, { month: 'long', year: 'numeric' });
    const dow = Array.from({ length: 7 }, (_, i) => new Date(2024, 0, 1 + i).toLocaleDateString(loc, { weekday: 'short' }));

    let cells = '<span></span>'.repeat(lead);
    for (let d = 1; d <= nDays; d++) {
      const dt = new Date(first.getFullYear(), first.getMonth(), d), key = isoDay(dt);
      if (this._isOpen(dt)) {
        const aria = dt.toLocaleDateString(loc, { weekday: 'long', day: 'numeric', month: 'long' });
        cells += `<button type="button" class="day" part="day" data-act="day" data-v="${key}" aria-pressed="${s.day === key}" aria-label="${esc(aria)}">${d}</button>`;
      } else cells += `<span>${d}</span>`;
    }
    const nextDisabled = new Date(first.getFullYear(), first.getMonth() + 1, 1) >= max;

    let slotsHtml = `<p class="hint">${esc(t.pickDateFirst)}</p>`;
    if (s.day) {
      const label = fromIso(s.day).toLocaleDateString(loc, { weekday: 'long', day: 'numeric', month: 'long' });
      const list = this._slotsFor(s.day);
      slotsHtml = `<p class="daylabel">${esc(label)}</p>` + (list.length
        ? `<div class="slots${this._slotsEnter ? ' enter' : ''}" role="group" aria-label="${esc(t.step3)}">${list.map((h) => `<button type="button" class="slot" part="slot" data-act="slot" data-v="${h}" aria-pressed="${s.slot === h}">${h}</button>`).join('')}</div>`
        : `<p class="hint">${esc(t.noSlot)}</p>`);
    }

    // On conserve la saisie entre deux rendus.
    const keep = Object.fromEntries([...this._root.querySelectorAll('.field')].map((f) => [f.name, f.value]));
    const field = (name, label, type = 'text', ac = '', req = false) =>
      `<label part="label">${esc(label)}<input class="field" part="field" name="${name}" type="${type}" ${ac ? `autocomplete="${ac}"` : ''} ${req ? 'required' : ''} value="${esc(keep[name] ?? '')}"></label>`;

    this._root.innerHTML = `
      <form class="card${this._enter ? ' enter' : ''}" part="card" novalidate>
        <div class="col" part="column">
          <h3>${esc(t.step1)}</h3>
          ${c.services.map((x) => `<button type="button" class="opt" part="option" data-act="service" data-v="${esc(x.id)}" aria-pressed="${s.service === x.id}"><b>${esc(x.label)}</b>${x.detail ? `<small>${esc(x.detail)}</small>` : ''}</button>`).join('')}
          ${c.places.length ? `<h3 class="sub">${esc(t.place)}</h3>
          <div class="pills">${c.places.map((p) => `<button type="button" class="pill" part="pill" data-act="place" data-v="${esc(p.id)}" aria-pressed="${s.place === p.id}">${esc(p.label)}</button>`).join('')}</div>` : ''}
        </div>
        <div class="col" part="column">
          <h3>${esc(t.step2)}</h3>
          <div class="nav">
            <button type="button" class="arrow" data-act="prev" aria-label="${esc(t.prevMonth)}" ${s.m <= 0 ? 'disabled' : ''}>${ICON_PREV}</button>
            <p aria-live="polite">${esc(monthLabel)}</p>
            <button type="button" class="arrow" data-act="next" aria-label="${esc(t.nextMonth)}" ${nextDisabled ? 'disabled' : ''}>${ICON_NEXT}</button>
          </div>
          <div class="dow" aria-hidden="true">${dow.map((d) => `<span>${esc(d)}</span>`).join('')}</div>
          <div class="grid">${cells}</div>
          <p class="legend"><span><i></i>${esc(t.available)}</span><span><i class="on"></i>${esc(t.selected)}</span></p>
        </div>
        <div class="col" part="column">
          <h3>${esc(t.step3)}</h3>
          ${slotsHtml}
          <div class="fields">
            ${field('name', t.name, 'text', 'name', true)}
            ${field('email', t.email, 'email', 'email', true)}
            ${c.fields.phone ? field('tel', t.phone, 'tel', 'tel') : ''}
            ${c.fields.message ? `<label part="label">${esc(t.message)}<textarea class="field" part="field" name="message">${esc(keep.message ?? '')}</textarea></label>` : ''}
          </div>
          <p class="legal">${esc(t.privacy)}${c.privacyUrl ? ` <a href="${esc(c.privacyUrl)}" target="_blank" rel="noopener">${esc(t.privacyLink)}</a>` : ''}</p>
          ${s.error ? `<p class="err" role="alert">${esc(t.error)}</p>` : ''}
          <button type="submit" class="send" part="submit">${esc(s.sending ? t.sending : t.submit)}</button>
        </div>
      </form>`;
    this._enter = this._slotsEnter = false;
    this._syncSubmit();
  }

  _syncSubmit() {
    const btn = this._root.querySelector('.send');
    if (!btn) return;
    const f = this._root.querySelector('form');
    const ok = this._state.day && this._state.slot && f.name.value.trim() && /^\S+@\S+\.\S+$/.test(f.email.value.trim());
    btn.disabled = !ok || this._state.sending;
  }

  _onClick(e) {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const s = this._state, v = b.dataset.v;
    switch (b.dataset.act) {
      case 'service': s.service = v; if (s.day && !this._slotsFor(s.day).includes(s.slot)) s.slot = null; break;
      case 'place': s.place = v; break;
      case 'prev': s.m = Math.max(0, s.m - 1); break;
      case 'next': s.m += 1; break;
      case 'day': this._slotsEnter = s.day !== v; s.day = v; s.slot = null; break;
      case 'slot': s.slot = v; break;
      case 'again': Object.assign(s, { sent: false, day: null, slot: null, m: 0 }); this._root.innerHTML = ''; this._enter = true; break;
      default: return;
    }
    const focusKey = `[data-act="${b.dataset.act}"]${v ? `[data-v="${v}"]` : ''}`;
    this._render();
    this._root.querySelector(focusKey)?.focus({ preventScroll: true });
  }

  async _onSubmit(e) {
    e.preventDefault();
    const s = this._state, c = this._cfg, f = e.target;
    if (!s.day || !s.slot) return;
    const svc = this._service(), place = c.places.find((p) => p.id === s.place);
    const booking = {
      client: c.id ?? null,
      service: { id: svc.id, label: svc.label, duration: svc.duration ?? null },
      place: place ? { id: place.id, label: place.label } : null,
      date: s.day,
      time: s.slot,
      contact: { name: f.name.value.trim(), email: f.email.value.trim(), phone: f.tel?.value.trim() || null, message: f.message?.value.trim() || null },
    };
    const ev = new CustomEvent('alx-booking:submit', { detail: booking, bubbles: true, composed: true, cancelable: true });
    if (!this.dispatchEvent(ev)) return; // la page hôte gère l'envoi elle-même

    s.sending = true; s.error = false; this._syncSubmit();
    this._root.querySelector('.send').textContent = c.texts.sending;
    try {
      if (c.endpoint) {
        const res = await fetch(c.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(booking) });
        if (!res.ok) throw new Error(res.status);
      } else {
        await new Promise((r) => setTimeout(r, 600)); // démo : pas d'endpoint configuré
      }
      const dLabel = fromIso(s.day).toLocaleDateString(c.locale, { weekday: 'long', day: 'numeric', month: 'long' });
      s.recap = `${svc.label}${place ? ` (${place.label.toLowerCase()})` : ''}, ${dLabel} à ${s.slot}`;
      s.sent = true;
      this.dispatchEvent(new CustomEvent('alx-booking:sent', { detail: booking, bubbles: true, composed: true }));
    } catch (err) {
      console.error('[alx-booking]', err);
      s.error = true;
    }
    s.sending = false;
    this._render();
  }
}

if (!customElements.get('alx-booking')) customElements.define('alx-booking', AlxBooking);
export { AlxBooking };
