/*
 * Song ngữ VI / EN — chuyển nguyên cách làm của app cũ (index.html:2226-2282): giao diện viết bằng tiếng Việt,
 * chế độ EN thay chữ trên trang theo từ điển. Không đụng ô người dùng đang gõ (INPUT/TEXTAREA), có dịch
 * placeholder/title, tự dịch phần tử mới hiện ra (MutationObserver), nhớ lựa chọn trong localStorage.
 *
 * Từ điển: i18n/en-legacy.json (593 cặp của app cũ) + i18n/en-new.json (câu chữ của hệ thống mới, ghi đè nếu trùng).
 */
import legacy from '../i18n/en-legacy.json';
import added from '../i18n/en-new.json';

const EN = { ...legacy, ...added };
const NORM = {};
for (const k in EN) NORM[k.replace(/\s+/g, ' ').trim()] = EN[k];
// Thay theo chuỗi con chỉ với khoá đủ dài, khoá dài trước — tránh thay nhầm mảnh chữ ngắn.
const KEYS = Object.keys(EN).filter((k) => k.length >= 5).sort((a, b) => b.length - a.length);
const VI_CHARS = /[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/i;
const SKIP = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, INPUT: 1 };

let lang = 'vi';
try { lang = localStorage.getItem('hdrc_lang') === 'en' ? 'en' : 'vi'; } catch { /* trình duyệt chặn localStorage */ }

export const currentLang = () => lang;

/** Dịch một chuỗi hiển thị (khớp nguyên câu trước, rồi mới thay theo chuỗi con). */
export function trText(s) {
  if (lang !== 'en') return s;
  const t = s.trim();
  if (!t) return s;
  const exact = EN[t] ?? NORM[t.replace(/\s+/g, ' ')];
  if (exact !== undefined) return s.replace(t, exact);
  if (!VI_CHARS.test(s)) return s;
  let out = s;
  let hit = false;
  for (const k of KEYS) {
    if (out.includes(k)) { out = out.split(k).join(EN[k]); hit = true; }
  }
  // Còn sót từ tiếng Việt viết thường thì giữ nguyên câu (tránh "No có lịch hẹn", dịch nhầm chức danh); tên riêng viết hoa thì được.
  return hit && !leftoverVi(out) ? out : s;
}

const leftoverVi = (s) => s.split(/[^\p{L}]+/u).some((w) => w && /\p{Ll}/u.test(w[0]) && VI_CHARS.test(w));

function applyLang(root) {
  if (lang !== 'en' || !root) return;
  if (root.nodeType === 3) {
    if (!SKIP[root.parentNode?.nodeName]) {
      const v = trText(root.nodeValue);
      if (v !== root.nodeValue) root.nodeValue = v;
    }
    return;
  }
  if (root.nodeType !== 1) return;
  // Ô nhập thêm thẳng vào trang: không đụng chữ người dùng gõ, nhưng vẫn dịch placeholder/title.
  if (SKIP[root.nodeName]) { translateAttrs([root]); return; }
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
    acceptNode: (n) => (SKIP[n.parentNode?.nodeName] || !/\S/.test(n.nodeValue) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT),
  });
  const todo = [];
  while (walker.nextNode()) todo.push(walker.currentNode);
  for (const n of todo) {
    const v = trText(n.nodeValue);
    if (v !== n.nodeValue) n.nodeValue = v;
  }
  const els = root.matches?.('[placeholder],[title],[aria-label]') ? [root] : [];
  translateAttrs([...els, ...root.querySelectorAll('[placeholder],[title],[aria-label]')]);
}

function translateAttrs(els) {
  for (const el of els) {
    for (const attr of ['placeholder', 'title', 'aria-label']) {
      const cur = el.getAttribute(attr);
      if (cur) { const v = trText(cur); if (v !== cur) el.setAttribute(attr, v); }
    }
  }
}

let busy = false;
new MutationObserver((ms) => {
  if (lang !== 'en' || busy) return;
  busy = true;
  try {
    for (const m of ms) {
      if (m.type === 'characterData') applyLang(m.target);
      else m.addedNodes.forEach(applyLang);
    }
  } finally { busy = false; }
}).observe(document.documentElement, { childList: true, subtree: true, characterData: true });

export function setLang(l) {
  lang = l === 'en' ? 'en' : 'vi';
  try { localStorage.setItem('hdrc_lang', lang); } catch { /* bỏ qua */ }
  document.documentElement.lang = lang;
  // Về tiếng Việt: tải lại trang cho sạch (giao diện gốc là tiếng Việt), như app cũ.
  if (lang === 'en') applyLang(document.body); else location.reload();
  document.querySelectorAll('[data-lang-toggle]').forEach((b) => { b.textContent = lang === 'en' ? 'VI' : 'EN'; });
}

/** Nút chuyển ngôn ngữ: hiện ngôn ngữ sẽ chuyển sang. */
export const langButtonHTML = (cls = 'btn ghost') =>
  `<button type="button" class="${cls}" data-lang-toggle title="Tiếng Việt / English" style="min-width:52px">${lang === 'en' ? 'VI' : 'EN'}</button>`;

document.addEventListener('click', (e) => {
  if (e.target.closest('[data-lang-toggle]')) setLang(lang === 'en' ? 'vi' : 'en');
});

if (lang === 'en') {
  document.documentElement.lang = 'en';
  applyLang(document.body);
}
