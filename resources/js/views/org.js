/*
 * Sơ đồ tổ chức — dựng cây theo cột "Quản lý trực tiếp" (manager_id) của nhân sự chưa nghỉ (app cũ: index.html:812-829).
 *
 * Vẽ bằng SVG thuần (khung, chữ, đường nối) — KHÔNG dùng HTML nhúng trong SVG (foreignObject): Safari / một số máy Mac vẽ
 * foreignObject sai chỗ và vẽ lại liên tục khi rê chuột (thẻ "nhảy", đè lên nhau, giật). Không có hiệu ứng rê chuột nào.
 * Bố cục cây tự tính (đơn giản, không chồng lấn); nhóm cấp dưới không có cấp dưới (≥ 4 người) xếp 2 cột cho gọn.
 * Di chuyển: nhấn giữ chuột rồi kéo; phóng to / thu nhỏ: chụm hai ngón, Ctrl / ⌘ + cuộn, hoặc nút − +  (d3-zoom, ISC).
 *
 * Một cây duy nhất: mọi người không có quản lý + "mồ côi" (quản lý đã nghỉ / không còn) gắn dưới gốc ảo HELIDIRECT.
 * Vòng lặp quản lý (A → B → A, hoặc tự quản lý mình) bị cắt ở một điểm, gắn tạm vào gốc, đánh dấu trên thẻ + banner.
 * Màn hẹp / khi chọn "Danh sách": cây thụt lề bằng HTML thường (cùng mô hình dữ liệu).
 * Mọi giá trị động đi qua esc(). localStorage chỉ giữ tuỳ chọn hiển thị (hướng cây, kiểu xem).
 */
import { get } from '../core/api.js';
import { esc, toast } from '../core/dom.js';
import { wireXlsx, xlsxBar } from '../core/excel.js';
import { printDoc, todayVN } from '../core/print.js';
import { isHR, perm } from '../core/session.js';
import { openEmployee } from './people.js';

export const READY = true;

const COMPANY = 'HELIDIRECT';
const ROOT = '__org_root__';
const PREF_KEY = 'hdrc_org_view';
const CARD_W = 248;
const CARD_H = 128;
const NOMGR = '__org_nomgr__';
const GROUP_OPEN_MAX = 6; // nhóm "Chưa có quản lý trực tiếp" lớn hơn mức này thì thu gọn sẵn
const FONT = "Averta,'Avenir Next','Segoe UI',Inter,-apple-system,BlinkMacSystemFont,Roboto,Arial,sans-serif";
// Khoảng cách bố cục
const LEVEL_GAP = 64;   // giữa hai cấp
const SIB_GAP = 22;     // giữa hai nhánh cạnh nhau
const COL_GAP = 36;     // giữa hai cột của nhóm xếp gọn
const ROW_GAP = 18;     // giữa hai hàng của nhóm xếp gọn
const COMPACT_MIN = 4;  // từ mấy cấp dưới (đều không có cấp dưới) thì xếp 2 cột
const SVGNS = 'http://www.w3.org/2000/svg';

/* Bảng màu phòng ban: dịu, cùng tông chuẩn HD đen-trắng-xám; đủ tối để chữ trắng trên nền đạt tương phản ≥ 4.5:1. */
const PALETTE = ['#3d5a80', '#2f6b4f', '#7a3e5e', '#8a5a12', '#2e6f77', '#5b5f97', '#9e3b32', '#5a6b2f',
  '#6b4f8a', '#80461b', '#4f5d6b', '#336b87'];
const NO_DEPT = '#8c8c8c';

let libPromise = null;
const loadLib = () => (libPromise ??= Promise.all([import('d3-zoom'), import('d3-selection')])
  .then(([z, sel]) => ({ zoom: z.zoom, zoomIdentity: z.zoomIdentity, select: sel.select }))
  .catch((e) => { libPromise = null; throw e; }));

/**
 * Chỉ di chuyển khi NHẤN GIỮ chuột rồi kéo; phóng to / thu nhỏ khi chụm hai ngón trên trackpad (trình duyệt gửi wheel
 * kèm ctrlKey) hoặc giữ Ctrl / ⌘ rồi cuộn. Cuộn thường / lướt hai ngón trên trackpad thì cuộn trang như bình thường.
 */
function zoomFilter(event) {
  if (event.type === 'wheel') return event.ctrlKey || event.metaKey;
  if (event.type === 'dblclick') return false;
  if (event.type.startsWith('touch')) return true; // điện thoại: kéo / chụm
  return !event.ctrlKey && !event.button;          // chuột trái nhấn giữ
}

/** Độ phóng mỗi lần wheel: chụm trackpad (ctrlKey, bước nhỏ) nhạy như mặc định; Ctrl/⌘ + nấc cuộn chuột ~20% một nấc. */
function wheelDelta(event) {
  const unit = event.deltaMode === 1 ? 0.05 : event.deltaMode ? 1 : 0.002;
  const pinch = event.ctrlKey && Math.abs(event.deltaY) < 50;
  return -event.deltaY * unit * (pinch ? 10 : 1.3);
}

/* ------------------------------ Mô hình dữ liệu (thuần, không đụng DOM) ------------------------------ */

const fold = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/gi, 'd').toLowerCase();

function levelRank(lv) {
  const s = fold(lv);
  if (/director|giam doc|ceo|coo|cfo|bod/.test(s)) return 0;
  if (/manager|truong phong|quan ly|head/.test(s)) return 1;
  if (/lead|truong nhom|supervisor/.test(s)) return 2;
  return s ? 3 : 4;
}

/** Chữ viết tắt: chữ đầu của từ đầu + từ cuối ("Nguyễn Văn An" → "NA"). */
export function initials(name) {
  const w = String(name || '').trim().split(/\s+/).filter(Boolean);
  if (!w.length) return '?';
  if (w.length === 1) return w[0].slice(0, 2).toUpperCase();
  return (w[0][0] + w[w.length - 1][0]).toUpperCase();
}

/**
 * Dựng một cây duy nhất từ danh bạ.
 * Trả về { nodes (gốc ảo + mỗi nhân sự), byId, children, cycles: [[id...]], orphans: [id], depts, bus, count }.
 * Node: { id, parentId, emp, _virtual, _group, _direct, _total, _cycle, _cut, _orphan, _expanded }.
 * Người không có quản lý và cũng không có cấp dưới (thường là dữ liệu chưa điền) gom vào nhóm ảo
 * "Chưa có quản lý trực tiếp" dưới gốc — để cấu trúc quản lý thật không bị dìm giữa một hàng dài thẻ lẻ.
 */
export function buildOrgModel(employees, company = COMPANY) {
  const active = (employees || []).filter((e) => e && e.id && e.status !== 'left')
    .sort((a, b) => levelRank(a.level) - levelRank(b.level) || String(a.full_name || '').localeCompare(String(b.full_name || ''), 'vi'));
  const ids = new Set(active.map((e) => e.id));
  const parent = new Map();
  const orphans = [];
  for (const e of active) {
    const m = e.manager_id || null;
    if (m && ids.has(m)) parent.set(e.id, m);
    else {
      parent.set(e.id, ROOT);
      if (m) orphans.push(e.id);
    }
  }
  // Phát hiện vòng lặp: đi ngược theo quản lý; gặp lại nút đang trên đường đi = vòng. Cắt tại nút gặp lại.
  const state = new Map(); // 1 = đang đi, 2 = xong
  const cycles = [];
  const inCycle = new Set();
  const cut = new Set();
  for (const e of active) {
    const path = [];
    let cur = e.id;
    while (cur !== ROOT && !state.get(cur)) { state.set(cur, 1); path.push(cur); cur = parent.get(cur); }
    if (cur !== ROOT && state.get(cur) === 1) {
      const cyc = path.slice(path.indexOf(cur));
      cycles.push(cyc);
      cyc.forEach((id) => inCycle.add(id));
      cut.add(cur);
      parent.set(cur, ROOT);
    }
    path.forEach((id) => state.set(id, 2));
  }

  const children = new Map([[ROOT, []]]);
  for (const e of active) children.set(e.id, []);
  for (const e of active) children.get(parent.get(e.id)).push(e.id);
  // Gom người lẻ dưới gốc vào nhóm, chỉ khi gốc còn ít nhất một nhánh có cấp dưới (nếu cả công ty phẳng thì thôi).
  const loose = children.get(ROOT).filter((id) => !children.get(id).length && !cut.has(id));
  const grouped = loose.length >= 2 && loose.length < children.get(ROOT).length;
  if (grouped) {
    children.set(NOMGR, loose);
    children.set(ROOT, children.get(ROOT).filter((id) => !loose.includes(id)).concat(NOMGR));
    loose.forEach((id) => parent.set(id, NOMGR));
  }
  const total = new Map();
  const countTotal = (id) => {
    if (total.has(id)) return total.get(id);
    let n = 0;
    for (const c of children.get(id)) n += 1 + countTotal(c);
    total.set(id, n);
    return n;
  };

  const depts = [...new Set(active.map((e) => e.department).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'vi'));
  const bus = [...new Set(active.map((e) => e.business_unit).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'vi'));
  const rootNode = { id: ROOT, parentId: null, _virtual: true, name: company,
    _direct: children.get(ROOT).length, _total: active.length, _expanded: true };
  const nodes = [rootNode];
  const byId = new Map([[ROOT, rootNode]]);
  for (const e of active) {
    const n = { id: e.id, parentId: parent.get(e.id), emp: e,
      _direct: children.get(e.id).length, _total: countTotal(e.id),
      _cycle: inCycle.has(e.id), _cut: cut.has(e.id), _orphan: orphans.includes(e.id),
      _expanded: !(grouped && parent.get(e.id) === NOMGR && loose.length > GROUP_OPEN_MAX) };
    nodes.push(n);
    byId.set(e.id, n);
  }
  // Nhóm đứng cuối hàng con của gốc (sau các nhánh thật).
  if (grouped) {
    const g = { id: NOMGR, parentId: ROOT, _virtual: true, _group: true, name: 'Chưa có quản lý trực tiếp',
      _direct: loose.length, _total: loose.length, _expanded: true };
    nodes.push(g);
    byId.set(NOMGR, g);
  }
  return { nodes, byId, children, cycles, orphans, depts, bus, count: active.length, grouped: grouped ? loose.length : 0 };
}

/** Tập id thoả bộ lọc (null = không lọc). */
function hitSet(model, { q, dept, bu }) {
  if (!q && !dept && !bu) return null;
  const fq = fold(q);
  const hits = new Set();
  for (const n of model.nodes) {
    if (n._virtual) continue;
    const e = n.emp;
    if (dept && e.department !== dept) continue;
    if (bu && e.business_unit !== bu) continue;
    if (fq && !fold([e.full_name, e.employee_code, e.title, e.email].join(' ')).includes(fq)) continue;
    hits.add(n.id);
  }
  return hits;
}

/** "Chỉ nhánh phù hợp": người khớp + cấp trên của họ (đường lên gốc) + toàn bộ cấp dưới. */
function branchSet(model, hits) {
  const keep = new Set([ROOT]);
  const down = (id) => { for (const c of model.children.get(id) || []) if (!keep.has(c)) { keep.add(c); down(c); } };
  for (const id of hits) {
    let cur = id;
    while (cur && !keep.has(cur)) { keep.add(cur); cur = model.byId.get(cur)?.parentId; }
    down(id);
  }
  return keep;
}

/* ------------------------------ Thẻ nhân sự (SVG thuần) ------------------------------ */

function colorMap(depts) {
  const m = new Map();
  depts.forEach((d, i) => m.set(d, PALETTE[i % PALETTE.length]));
  return m;
}

/** Cắt chữ cho vừa bề rộng (đo bằng canvas, cùng font với SVG) — SVG không có text-overflow: ellipsis. */
let measureCtx = null;
function fit(text, px, weight, maxW) {
  const s = String(text ?? '');
  measureCtx ??= document.createElement('canvas').getContext('2d');
  measureCtx.font = `${weight} ${px}px ${FONT}`;
  if (measureCtx.measureText(s).width <= maxW) return s;
  let lo = 0;
  let hi = s.length;
  while (lo < hi) { const mid = (lo + hi + 1) >> 1; if (measureCtx.measureText(s.slice(0, mid) + '…').width <= maxW) lo = mid; else hi = mid - 1; }
  return s.slice(0, lo).trimEnd() + '…';
}
const textW = (text, px, weight) => { fit('', px, weight, 0); return measureCtx.measureText(String(text)).width; };

const T = (x, y, text, { size = 12, weight = 400, fill = '#444', anchor = 'start', ls = 0 } = {}) =>
  `<text x="${x}" y="${y}" font-size="${size}" font-weight="${weight}" fill="${fill}" text-anchor="${anchor}"${ls ? ` letter-spacing="${ls}"` : ''}>${esc(text)}</text>`;

function pillSVG(x, y, text, fg, bg, bd) {
  const w = Math.ceil(textW(text, 10.5, 700)) + 14;
  return { w, svg: `<rect x="${x}" y="${y}" width="${w}" height="18" rx="9" fill="${bg}" stroke="${bd}"/>${T(x + w / 2, y + 12.5, text, { size: 10.5, weight: 700, fill: fg, anchor: 'middle' })}` };
}

/** Một thẻ (toạ độ trong thẻ: 0..CARD_W × 0..CARD_H). */
function cardSVG(n, colors) {
  const W = CARD_W;
  const H = CARD_H;
  const ring = n._highlighted ? '<rect x="-3" y="-3" width="254" height="134" rx="10" fill="none" stroke="#000" stroke-width="3"/>'
    : n._ring ? '<rect x="-2" y="-2" width="252" height="132" rx="9" fill="none" stroke="#000" stroke-width="2"/>' : '';
  if (n._group) {
    return `<rect width="${W}" height="${H}" rx="8" fill="#f5f5f5" stroke="#999" stroke-dasharray="4 3"/>
      ${T(16, 30, fit(n.name, 13.5, 700, W - 32), { size: 13.5, weight: 700, fill: '#000' })}
      ${T(16, 50, 'Điền cột "Quản lý trực tiếp" trong', { size: 11.5, fill: '#666' })}
      ${T(16, 66, 'Danh bạ để xếp vào đúng nhánh.', { size: 11.5, fill: '#666' })}
      <line x1="16" y1="${H - 30}" x2="${W - 16}" y2="${H - 30}" stroke="#e0e0e0"/>
      <text x="16" y="${H - 12}" font-size="12" fill="#444"><tspan font-weight="700" fill="#000">${n._total}</tspan> người</text>${ring}`;
  }
  if (n._virtual) {
    return `<rect width="${W}" height="${H}" rx="8" fill="#000"/>
      ${T(16, 36, fit(n.name, 18, 700, W - 32), { size: 18, weight: 700, fill: '#fff', ls: 2.4 })}
      ${T(16, 54, 'SƠ ĐỒ TỔ CHỨC', { size: 11, fill: '#bdbdbd', ls: 1 })}
      <line x1="16" y1="${H - 32}" x2="${W - 16}" y2="${H - 32}" stroke="#333"/>
      <text x="16" y="${H - 13}" font-size="12" fill="#e6e6e6"><tspan font-weight="700" fill="#fff">${n._total}</tspan> nhân sự · <tspan font-weight="700" fill="#fff">${colors.size}</tspan> phòng ban</text>${ring}`;
  }
  const e = n.emp;
  const c = colors.get(e.department) || NO_DEPT;
  const unit = [e.department, e.business_unit].filter(Boolean).join(' · ');
  let px = 12;
  let pills = '';
  for (const [t, fg, bg, bd] of [
    e.level && [e.level, '#000', '#f5f5f5', '#e6e6e6'],
    e.status === 'probation' && ['Thử việc', '#8a5a12', '#fbf3e6', '#e9d3ad'],
    n._cycle && ['Vòng lặp quản lý', '#9e3b32', '#f9ecea', '#ddc6c3'],
    n._orphan && ['Quản lý đã nghỉ', '#666', '#fff', '#ccc'],
  ].filter(Boolean)) {
    const p = pillSVG(px, 78, t, fg, bg, bd);
    if (px + p.w > W - 12) break;
    pills += p.svg;
    px += p.w + 4;
  }
  const foot = n._direct
    ? `<text x="12" y="${H - 9}" font-size="11" fill="#666"><tspan font-weight="700" fill="#000">${n._direct}</tspan> trực tiếp  ·  <tspan font-weight="700" fill="#000">${n._total}</tspan> tổng</text>`
    : T(12, H - 9, 'Không có cấp dưới', { size: 11, fill: '#666' });
  // Viền trên 4px màu phòng ban: nền thẻ màu, thân trắng bo góc dưới, rồi viền xám bao ngoài.
  return `<rect width="${W}" height="${H}" rx="8" fill="${c}"/>
    <path d="M0,4H${W}V${H - 8}a8,8 0 0 1 -8,8H8a8,8 0 0 1 -8,-8Z" fill="#fff"/>
    <rect width="${W}" height="${H}" rx="8" fill="none" stroke="#ccc"/>
    <circle cx="31" cy="33" r="19" fill="${c}"/>
    ${T(31, 37.5, initials(e.full_name), { size: 13.5, weight: 700, fill: '#fff', anchor: 'middle', ls: 0.5 })}
    ${T(60, 29, fit(e.full_name, 13.5, 700, W - 72), { size: 13.5, weight: 700, fill: '#000' })}
    ${T(60, 46, fit(e.title || '—', 12, 400, W - 72), { size: 12 })}
    ${T(12, 69, fit(unit || '—', 11.5, 400, W - 24), { size: 11.5, fill: '#666' })}
    ${pills}
    <line x1="12" y1="${H - 26}" x2="${W - 12}" y2="${H - 26}" stroke="#e6e6e6"/>
    ${foot}${e.employee_code ? T(W - 12, H - 9, e.employee_code, { size: 11, fill: '#999', anchor: 'end' }) : ''}${ring}`;
}

/* ------------------------------ Bố cục cây (tự tính) ------------------------------ */

/**
 * Cây hiển thị: node có con hiện khi có ít nhất một con _expanded (cùng quy ước với Danh sách).
 * Trả về { items: [{n, x, y}] (tâm thẻ), links: [path d], bounds }. layout 'top' (trên → dưới) | 'left' (trái → phải).
 */
function layoutTree(model, keep, layout) {
  const top = layout === 'top';
  const BW = top ? CARD_W : CARD_H;      // kích thước theo chiều ngang của cấp (breadth)
  const LV = (top ? CARD_H : CARD_W) + LEVEL_GAP;
  const kidsOf = (id) => (model.children.get(id) || []).filter((k) => !keep || keep.has(k));
  const shown = (id) => { const k = kidsOf(id); return k.length && k.some((c) => model.byId.get(c)._expanded) ? k : []; };
  const compact = (id) => { const k = shown(id); return top && k.length >= COMPACT_MIN && k.every((c) => !shown(c).length); };
  const size = new Map();
  const measure = (id) => {
    const k = shown(id);
    let w = BW;
    if (k.length && compact(id)) w = Math.max(BW, 2 * CARD_W + COL_GAP);
    else if (k.length) w = Math.max(BW, k.reduce((a, c) => a + measure(c), 0) + SIB_GAP * (k.length - 1));
    size.set(id, w);
    return w;
  };
  // Manager cao nhất của mỗi nhánh (không có Manager phía trên) đứng chung một hàng: nhánh ngắn hơn
  // (vd BOD → R&D Manager) thì kéo dài đường nối xuống, để các trưởng bộ phận ngang hàng nhau.
  const lift = new Map();
  const heads = [];
  const findHeads = (id, depth, under) => {
    const mgr = !under && model.byId.get(id)?.emp?.level === 'Manager';
    if (mgr) heads.push([id, depth]);
    if (!compact(id)) shown(id).forEach((c) => findHeads(c, depth + 1, under || mgr));
  };
  findHeads(ROOT, 0, false);
  const headRow = Math.max(0, ...heads.map(([, d]) => d));
  heads.forEach(([id, d]) => { if (d < headRow) lift.set(id, headRow - d); });

  const items = [];
  const links = [];
  const pos = new Map();
  const place = (id, left, natural) => {
    const depth = natural + (lift.get(id) || 0);
    const w = size.get(id);
    const b = left + w / 2;
    const d = depth * LV + (top ? CARD_H : CARD_W) / 2;
    const p = top ? { x: b, y: d } : { x: d, y: b };
    pos.set(id, p);
    items.push({ n: model.byId.get(id), ...p });
    const k = shown(id);
    if (!k.length) return;
    if (compact(id)) {
      const x0 = p.x - (2 * CARD_W + COL_GAP) / 2;
      const yStart = (depth + 1) * LV + CARD_H / 2;
      k.forEach((c, i) => {
        const cp = { x: x0 + (i % 2) * (CARD_W + COL_GAP) + CARD_W / 2, y: yStart + Math.floor(i / 2) * (CARD_H + ROW_GAP) };
        pos.set(c, cp);
        items.push({ n: model.byId.get(c), ...cp });
        const edge = i % 2 ? cp.x - CARD_W / 2 : cp.x + CARD_W / 2;
        links.push({ from: id, to: c, d: `M${p.x},${cp.y}H${edge}` });
      });
      const lastY = yStart + Math.floor((k.length - 1) / 2) * (CARD_H + ROW_GAP);
      links.push({ from: id, to: k[k.length - 1], trunk: true, d: `M${p.x},${p.y + CARD_H / 2}V${lastY}` });
      return;
    }
    let cur = left + (w - (k.reduce((a, c) => a + size.get(c), 0) + SIB_GAP * (k.length - 1))) / 2;
    for (const c of k) {
      place(c, cur, depth + 1);
      cur += size.get(c) + SIB_GAP;
      const cp = pos.get(c);
      links.push({ from: id, to: c, d: top
        ? `M${p.x},${p.y + CARD_H / 2}V${p.y + CARD_H / 2 + LEVEL_GAP / 2}H${cp.x}V${cp.y - CARD_H / 2}`
        : `M${p.x + CARD_W / 2},${p.y}H${p.x + CARD_W / 2 + LEVEL_GAP / 2}V${cp.y}H${cp.x - CARD_W / 2}` });
    }
  };
  measure(ROOT);
  place(ROOT, 0, 0);
  const xs = items.map((i) => i.x);
  const ys = items.map((i) => i.y);
  const bounds = { x0: Math.min(...xs) - CARD_W / 2, x1: Math.max(...xs) + CARD_W / 2, y0: Math.min(...ys) - CARD_H / 2, y1: Math.max(...ys) + CARD_H / 2 + 14 };
  return { items, links, bounds, kidsOf, shown };
}

/** Toàn bộ nội dung SVG (không gồm thẻ <svg>): đường nối, thẻ, nút thu / mở. */
function chartSVG(model, colors, lay) {
  const hi = (id) => model.byId.get(id)?._upToTheRootHighlighted;
  const linkSvg = lay.links.map((l) => {
    const on = hi(l.from) && (l.trunk ? true : hi(l.to));
    return `<path d="${l.d}" fill="none" stroke="${on ? '#000' : '#b3b3b3'}" stroke-width="${on ? 2.5 : 1.25}"/>`;
  });
  const cards = lay.items.map(({ n, x, y }) => {
    const kids = lay.kidsOf(n.id);
    const open = lay.shown(n.id).length > 0;
    const tg = kids.length ? `<g class="org-tg" data-tg="${esc(n.id)}" transform="translate(${CARD_W / 2 - 28},${CARD_H - 2})">
        <rect width="56" height="20" rx="10" fill="#fff" stroke="#999"/>${T(28, 14, `${open ? '−' : '+'} ${kids.length}`, { size: 11, weight: 700, fill: '#000', anchor: 'middle' })}</g>` : '';
    const dim = n._dim ? ` opacity="${n._upToTheRootHighlighted ? 0.6 : 0.28}"` : '';
    const tip = n._virtual ? n.name : [n.emp.full_name, n.emp.title].filter(Boolean).join(' — ');
    return `<g class="org-node${n._virtual ? ' v' : ''}" data-id="${esc(n.id)}" transform="translate(${x - CARD_W / 2},${y - CARD_H / 2})"${dim}>
      <title>${esc(tip)}</title>${cardSVG(n, colors)}</g>${tg ? `<g transform="translate(${x - CARD_W / 2},${y - CARD_H / 2})">${tg}</g>` : ''}`;
  });
  return `<g class="org-links">${linkSvg.join('')}</g><g class="org-cards">${cards.join('')}</g>`;
}

/* ------------------------------ Danh sách thụt lề (điện thoại / thay thế) ------------------------------ */

function listHTML(model, colors, keep) {
  const row = (id) => {
    const n = model.byId.get(id);
    const kids = (model.children.get(id) || []).filter((k) => !keep || keep.has(k));
    const tg = kids.length
      ? `<button type="button" class="org-li-tg" data-tg aria-expanded="${kids.some((k) => model.byId.get(k)._expanded)}" aria-label="Thu gọn / mở">${kids.some((k) => model.byId.get(k)._expanded) ? '−' : '+'}</button>`
      : '<span class="org-li-tg sp"></span>';
    let body;
    if (n._group) {
      body = `<div class="org-li-card grp"><b>${esc(n.name)}</b><span class="meta"><span>${n._total}</span> <span>người</span></span></div>`;
    } else if (n._virtual) {
      body = `<div class="org-li-card root"><b>${esc(n.name)}</b><span class="meta"><span>${n._total}</span> <span>nhân sự</span></span></div>`;
    } else {
      const e = n.emp;
      const c = colors.get(e.department) || NO_DEPT;
      body = `<button type="button" class="org-li-card" data-id="${esc(e.id)}" style="border-left-color:${c}">
        <span class="org-av" style="background:${c}">${esc(initials(e.full_name))}</span>
        <span class="org-li-txt"><b>${esc(e.full_name)}</b>
          <span class="meta">${esc([e.title, e.department, e.business_unit].filter(Boolean).join(' · ') || '—')}</span></span>
        <span class="org-li-tags">${e.status === 'probation' ? '<span class="tag org-t-prob">Thử việc</span>' : ''}${n._cycle ? '<span class="tag org-t-cyc">Vòng lặp</span>' : ''}${n._direct ? `<span class="tag">${n._direct}/${n._total}</span>` : ''}</span>
      </button>`;
    }
    const open = !kids.length || kids.some((k) => model.byId.get(k)._expanded);
    const cls = [open ? '' : 'closed', n._dim ? 'dim' : '', n._match ? 'hit' : '', n._highlighted ? 'focus' : ''].filter(Boolean).join(' ');
    return `<li class="${cls}" data-node="${esc(id)}"><div class="org-li-row">${tg}${body}</div>${kids.length ? `<ul>${kids.map(row).join('')}</ul>` : ''}</li>`;
  };
  return `<ul class="org-list">${row(ROOT)}</ul>`;
}

/** Giữ tương thích: HTML cây thụt lề từ danh bạ thô. */
export function orgTreeHTML(employees) {
  const model = buildOrgModel(employees);
  if (!model.count) return '<div class="empty">Chưa có nhân sự. Thêm nhân sự ở tab Danh bạ.</div>';
  return listHTML(model, colorMap(model.depts), null);
}

/* ------------------------------ Màn hình ------------------------------ */

function readPref() {
  try { return JSON.parse(localStorage.getItem(PREF_KEY) || '{}') || {}; } catch { return {}; }
}
function savePref(p) {
  try { localStorage.setItem(PREF_KEY, JSON.stringify({ layout: p.layout, mode: p.mode })); } catch { /* bị chặn: bỏ qua */ }
}

export async function renderOrg(view, toolbar) {
  const pref = readPref();
  const st = {
    emps: [], model: null, colors: new Map(), error: '',
    q: '', dept: '', bu: '', branch: false,
    layout: pref.layout === 'left' ? 'left' : 'top',
    mode: pref.mode === 'list' || pref.mode === 'chart' ? pref.mode : (window.innerWidth < 700 ? 'list' : 'chart'),
    hits: null, hitList: [], hitIdx: -1,
  };
  const canOpen = () => perm('employees', 'view');
  const pctx = { st: { employees: [] }, reload: () => reload(), empName: (id) => st.emps.find((e) => e.id === id)?.full_name || '' };

  toolbar.innerHTML = `<input type="search" id="orgQ" placeholder="Tìm tên, mã, chức danh..." autocomplete="off">
    <select id="orgDept" aria-label="Phòng ban"><option value="">Mọi phòng ban</option></select>
    <select id="orgBu" aria-label="BU"><option value="">Mọi BU</option></select>
    <label class="org-chk"><input type="checkbox" id="orgBranch"> <span>Chỉ hiện nhánh phù hợp</span></label>
    <span class="meta" id="orgHits"></span>
    <span class="spacer"></span>${xlsxBar('employees', { module: 'employees', importable: isHR() })}`;
  const $t = (id) => toolbar.querySelector('#' + id);

  view.innerHTML = `<div class="org-wrap">
    <div class="org-bar">
      <span class="org-seg" role="group" aria-label="Kiểu xem">
        <button type="button" class="btn sm" data-mode="chart">Sơ đồ</button><button type="button" class="btn sm" data-mode="list">Danh sách</button></span>
      <span class="org-ctl" data-chart-only>
        <button type="button" class="btn sm" data-act="out" title="Thu nhỏ" aria-label="Thu nhỏ">−</button>
        <button type="button" class="btn sm" data-act="in" title="Phóng to" aria-label="Phóng to">+</button>
        <button type="button" class="btn sm" data-act="fit">Vừa màn hình</button>
        <button type="button" class="btn sm" data-act="layout"></button></span>
      <span class="org-ctl">
        <button type="button" class="btn sm" data-act="expand">Mở hết</button>
        <button type="button" class="btn sm" data-act="collapse">Thu gọn</button></span>
      <span class="spacer"></span>
      <span class="org-ctl" data-chart-only>
        <button type="button" class="btn sm" data-act="png">Xuất PNG</button>
        <button type="button" class="btn sm" data-act="print">In</button></span>
    </div>
    <div id="orgWarn"></div>
    <div class="org-legend" id="orgLegend"></div>
    <div class="org-stage" id="orgStage"></div>
    <p class="meta org-foot"><span>Sơ đồ dựng tự động từ cột "Quản lý trực tiếp" trong Danh bạ nhân sự.</span> <span>Nhấn giữ chuột và kéo để di chuyển · chụm hai ngón trên trackpad hoặc giữ Ctrl / ⌘ + cuộn để phóng to / thu nhỏ (hoặc nút − +) · bấm thẻ để mở hồ sơ.</span></p>
  </div>`;
  const $v = (id) => view.querySelector('#' + id);
  const stage = $v('orgStage');

  /* ---- cờ hiển thị trên node ---- */
  const applyFlags = () => {
    const m = st.model;
    st.hits = hitSet(m, st);
    st.hitList = st.hits ? m.nodes.filter((n) => st.hits.has(n.id)).map((n) => n.id) : [];
    for (const n of m.nodes) {
      n._match = !!(st.hits && st.hits.has(n.id));
      n._dim = !!(st.hits && !n._virtual && !n._match);
      n._ring = n._match && !!st.q; // viền đậm chỉ khi tìm theo chữ; lọc phòng ban / BU chỉ làm mờ phần còn lại
      n._highlighted = false;
      n._upToTheRootHighlighted = false;
    }
    if (st.hits) for (const id of st.hits) m.byId.get(id)._expanded = true;
    const hitsEl = $t('orgHits');
    if (hitsEl) hitsEl.textContent = st.hits ? `${st.hits.size} người phù hợp` : '';
  };
  const visibleData = () => {
    const keep = st.branch && st.hits ? branchSet(st.model, st.hits) : null;
    return { keep, data: keep ? st.model.nodes.filter((n) => keep.has(n.id)) : st.model.nodes };
  };

  /* ---- sơ đồ SVG ---- */
  // Vừa phần còn lại của màn hình; màn thấp / điện thoại (khung nằm dưới thanh công cụ) thì gần hết chiều cao màn hình.
  const stageHeight = () => {
    const avail = window.innerHeight - (stage.getBoundingClientRect().top + window.scrollY) - 46;
    return Math.round(avail >= 420 ? avail : Math.max(380, window.innerHeight - 90));
  };
  const cv = { lib: null, svg: null, vp: null, zoom: null, sel: null, lay: null, w: 0, h: 0 };
  const setTransform = (t) => cv.sel.call(cv.zoom.transform, t);
  const fitBounds = (b, maxK = 1) => {
    const bw = b.x1 - b.x0;
    const bh = b.y1 - b.y0;
    const k = Math.max(0.15, Math.min(maxK, (0.94 * cv.w) / bw, (0.94 * cv.h) / bh));
    setTransform(cv.lib.zoomIdentity.translate(cv.w / 2 - k * (b.x0 + bw / 2), cv.h / 2 - k * (b.y0 + bh / 2)).scale(k));
  };
  const fitTo = (ids) => {
    if (!cv.lay) return;
    const its = ids ? cv.lay.items.filter((i) => ids.has(i.n.id)) : cv.lay.items;
    if (!its.length) return fitBounds(cv.lay.bounds);
    fitBounds({ x0: Math.min(...its.map((i) => i.x)) - CARD_W / 2, x1: Math.max(...its.map((i) => i.x)) + CARD_W / 2,
      y0: Math.min(...its.map((i) => i.y)) - CARD_H / 2, y1: Math.max(...its.map((i) => i.y)) + CARD_H / 2 });
  };
  /** Đưa thẻ vào giữa khung, tối thiểu mức zoom đọc được (k ≥ 1). */
  const zoomToNode = (id) => {
    const it = cv.lay?.items.find((i) => i.n.id === id);
    if (!it) return;
    const k = Math.max(1, cv.vp.__k || 1);
    setTransform(cv.lib.zoomIdentity.translate(cv.w / 2 - k * it.x, cv.h / 2 - k * it.y).scale(k));
  };
  const paint = () => {
    const { keep } = visibleData();
    cv.lay = layoutTree(st.model, keep, st.layout);
    cv.vp.innerHTML = chartSVG(st.model, st.colors, cv.lay);
  };

  async function drawChart({ fit = 'all' } = {}) {
    try {
      cv.lib ??= await loadLib();
    } catch {
      stage.innerHTML = '<div class="empty">Không tải được phần vẽ sơ đồ. Kiểm tra mạng rồi bấm lại "Sơ đồ", hoặc dùng chế độ "Danh sách".</div>';
      return;
    }
    if (!stage.isConnected || st.mode !== 'chart') return;
    if (!cv.svg || !cv.svg.isConnected) {
      stage.innerHTML = `<div class="org-canvas" id="orgCanvas"><svg xmlns="${SVGNS}" class="org-svg" font-family="${esc(FONT)}"><g class="org-vp"></g></svg></div>`;
      const canvas = stage.querySelector('#orgCanvas');
      cv.svg = canvas.querySelector('svg');
      cv.vp = cv.svg.querySelector('.org-vp');
      cv.h = stageHeight();
      canvas.style.height = `${cv.h}px`;
      cv.w = canvas.clientWidth;
      cv.svg.setAttribute('width', cv.w);
      cv.svg.setAttribute('height', cv.h);
      cv.sel = cv.lib.select(cv.svg);
      cv.zoom = cv.lib.zoom().filter(zoomFilter).wheelDelta(wheelDelta).scaleExtent([0.15, 3]).clickDistance(6)
        .on('zoom', (ev) => { cv.vp.setAttribute('transform', ev.transform.toString()); cv.vp.__k = ev.transform.k; });
      cv.sel.call(cv.zoom).on('dblclick.zoom', null);
      // Bấm (không kéo): nút thu / mở nhánh, hoặc thẻ → mở hồ sơ.
      cv.svg.addEventListener('click', (ev) => {
        const tg = ev.target.closest('[data-tg]');
        if (tg) {
          const id = tg.dataset.tg;
          const kids = cv.lay.kidsOf(id);
          const open = cv.lay.shown(id).length > 0;
          const close = (x) => { for (const c of cv.lay.kidsOf(x)) { st.model.byId.get(c)._expanded = false; close(c); } };
          if (open) close(id); else kids.forEach((c) => { st.model.byId.get(c)._expanded = true; });
          paint();
          return;
        }
        const node = ev.target.closest('.org-node');
        if (!node || node.classList.contains('v')) return;
        if (!canOpen()) return toast('Vai trò của bạn không mở được hồ sơ nhân sự.');
        openEmployee(node.dataset.id, pctx);
      });
      const svgEl = cv.svg;
      const onResize = () => {
        if (!svgEl.isConnected) { window.removeEventListener('resize', onResize); return; }
        cv.h = stageHeight();
        canvas.style.height = `${cv.h}px`;
        cv.w = canvas.clientWidth;
        svgEl.setAttribute('width', cv.w);
        svgEl.setAttribute('height', cv.h);
      };
      window.addEventListener('resize', onResize);
      fit = fit === 'none' ? 'all' : fit;
    }
    paint();
    if (fit === 'all') fitTo(null);
    else if (fit === 'hits' && st.hits) fitTo(st.hits);
  }

  /* ---- vẽ chung ---- */
  const drawWarn = () => {
    const m = st.model;
    const name = (id) => m.byId.get(id)?.emp?.full_name || id;
    let html = '';
    if (m.cycles.length) {
      html += `<div class="panel org-warn"><b>Phát hiện ${m.cycles.length} vòng lặp quản lý — cần sửa cột "Quản lý trực tiếp" trong Danh bạ</b> <span class="meta">(A → B: A báo cáo cho B)</span>
        ${m.cycles.map((c) => `<div class="meta">• ${c.map((id) => esc(name(id))).join(' → ')} → ${esc(name(c[0]))} <span>(tạm gắn</span> ${esc(name(c[0]))} <span>vào gốc)</span></div>`).join('')}</div>`;
    }
    if (m.orphans.length) {
      html += `<div class="meta org-orph">${m.orphans.length} <span>người có quản lý đã nghỉ hoặc không còn, tạm gắn dưới</span> ${esc(COMPANY)}: ${m.orphans.map((id) => esc(name(id))).join(', ')}.</div>`;
    }
    if (m.grouped) {
      html += `<div class="meta org-orph">${m.grouped} <span>người chưa có quản lý trực tiếp (và không có cấp dưới) được gom vào nhóm "Chưa có quản lý trực tiếp".</span></div>`;
    }
    $v('orgWarn').innerHTML = html;
  };
  const drawLegend = () => {
    $v('orgLegend').innerHTML = st.model.depts.map((d) => `<button type="button" class="org-chip${st.dept === d ? ' on' : ''}" data-dept="${esc(d)}">
      <i style="background:${st.colors.get(d)}"></i>${esc(d)}</button>`).join('');
  };
  const drawList = () => {
    const { keep } = visibleData();
    stage.innerHTML = `<div class="org-listwrap">${listHTML(st.model, st.colors, keep)}</div>`;
    const first = stage.querySelector('li.hit');
    if (first && st.hits) first.scrollIntoView({ block: 'nearest' });
  };
  const syncBar = () => {
    view.querySelectorAll('[data-mode]').forEach((b) => b.classList.toggle('primary', b.dataset.mode === st.mode));
    view.querySelectorAll('[data-chart-only]').forEach((el) => el.classList.toggle('hide', st.mode !== 'chart'));
    const lb = view.querySelector('[data-act="layout"]');
    if (lb) lb.textContent = st.layout === 'top' ? 'Ngang (trái → phải)' : 'Dọc (trên → dưới)';
  };
  const draw = (opts) => {
    syncBar();
    if (st.error) { stage.innerHTML = `<div class="empty">${esc(st.error)}</div>`; return; }
    if (!st.model.count) {
      stage.innerHTML = '<div class="empty">Chưa có nhân sự đang làm việc. Thêm nhân sự ở tab Danh bạ, điền cột "Quản lý trực tiếp" để dựng sơ đồ.</div>';
      return;
    }
    if (st.mode === 'chart') return drawChart(opts);
    cv.svg = null;
    drawList();
  };

  /* ---- tìm / lọc ---- */
  const focusHit = (i) => {
    if (!st.hitList.length) return;
    st.hitIdx = (i + st.hitList.length) % st.hitList.length;
    const id = st.hitList[st.hitIdx];
    for (const n of st.model.nodes) { n._highlighted = false; n._upToTheRootHighlighted = false; }
    const n = st.model.byId.get(id);
    n._highlighted = true;
    for (let p = st.model.byId.get(n.parentId); p; p = st.model.byId.get(p.parentId)) { p._upToTheRootHighlighted = true; p._expanded = true; }
    n._upToTheRootHighlighted = true;
    $t('orgHits').textContent = `${st.hitIdx + 1}/${st.hitList.length} — Enter: người tiếp theo`;
    if (st.mode === 'chart' && cv.svg) {
      paint();
      zoomToNode(id);
    } else if (st.mode === 'list') {
      drawList();
      stage.querySelector(`li[data-node="${CSS.escape(id)}"]`)?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
  };
  const refilter = async () => {
    applyFlags();
    drawLegend();
    await draw({ fit: st.q ? 'none' : st.hits && !st.branch ? 'hits' : 'all' });
    if (st.q && st.hitList.length) focusHit(0);
    else if (st.hits && !st.hits.size) toast('Không có nhân sự phù hợp.');
  };
  let tQ = 0;
  $t('orgQ').oninput = (ev) => {
    clearTimeout(tQ);
    tQ = setTimeout(() => { st.q = ev.target.value.trim(); refilter(); }, 220);
  };
  $t('orgQ').onkeydown = (ev) => {
    if (ev.key === 'Enter') { ev.preventDefault(); if (st.hitList.length) focusHit(st.hitIdx + (ev.shiftKey ? -1 : 1)); }
    if (ev.key === 'Escape') { ev.target.value = ''; st.q = ''; refilter(); }
  };
  $t('orgDept').onchange = (ev) => { st.dept = ev.target.value; refilter(); };
  $t('orgBu').onchange = (ev) => { st.bu = ev.target.value; refilter(); };
  $t('orgBranch').onchange = (ev) => { st.branch = ev.target.checked; refilter(); };
  $v('orgLegend').onclick = (ev) => {
    const b = ev.target.closest('[data-dept]');
    if (!b) return;
    st.dept = st.dept === b.dataset.dept ? '' : b.dataset.dept;
    $t('orgDept').value = st.dept;
    refilter();
  };

  /* ---- nút điều khiển ---- */
  const setAllExpanded = (flag) => {
    for (const n of st.model.nodes) n._expanded = flag || n._virtual || n.parentId === ROOT;
  };
  view.querySelector('.org-bar').onclick = (ev) => {
    const b = ev.target.closest('button');
    if (!b) return;
    if (b.dataset.mode) {
      if (st.mode === b.dataset.mode) return;
      st.mode = b.dataset.mode;
      savePref(st);
      draw({ fit: 'all' });
      return;
    }
    const act = b.dataset.act;
    if (act === 'expand' || act === 'collapse') {
      setAllExpanded(act === 'expand');
      if (st.mode === 'chart' && cv.svg) { paint(); fitTo(null); } else stage.querySelectorAll('.org-list li').forEach((li) => {
        const open = act === 'expand' || li.dataset.node === ROOT;
        li.classList.toggle('closed', !open);
        const tg = li.querySelector(':scope > .org-li-row > [data-tg]');
        if (tg) { tg.textContent = open ? '−' : '+'; tg.setAttribute('aria-expanded', String(open)); }
      });
      return;
    }
    if (!cv.svg) return;
    if (act === 'in') cv.zoom.scaleBy(cv.sel, 1.25);
    else if (act === 'out') cv.zoom.scaleBy(cv.sel, 0.8);
    else if (act === 'fit') fitTo(null);
    else if (act === 'layout') {
      st.layout = st.layout === 'top' ? 'left' : 'top';
      savePref(st);
      syncBar();
      paint();
      fitTo(null);
    } else if (act === 'png' || act === 'print') exportChart(act);
  };

  /** Toàn bộ sơ đồ (không theo mức zoom) thành một SVG độc lập: in trực tiếp (nét vector) hoặc chuyển sang PNG. */
  function standaloneSVG() {
    const b = cv.lay.bounds;
    const pad = 24;
    const w = Math.ceil(b.x1 - b.x0 + 2 * pad);
    const h = Math.ceil(b.y1 - b.y0 + 2 * pad);
    return { w, h, svg: `<svg xmlns="${SVGNS}" width="${w}" height="${h}" viewBox="${b.x0 - pad} ${b.y0 - pad} ${w} ${h}" font-family="${esc(FONT)}">
      <rect x="${b.x0 - pad}" y="${b.y0 - pad}" width="${w}" height="${h}" fill="#fff"/>${cv.vp.innerHTML}</svg>` };
  }
  function exportChart(kind) {
    if (!cv.lay) return;
    const { w, h, svg } = standaloneSVG();
    if (kind === 'print') {
      printDoc({ docName: 'Sơ đồ tổ chức', title: 'Sơ đồ tổ chức', meta: `${COMPANY} · ${st.model.count} nhân sự · ngày ${todayVN()}`,
        bodyHTML: `<div style="border:1px solid #ccc">${svg.replace(`width="${w}" height="${h}"`, 'width="100%" style="height:auto;display:block"')}</div>` });
      return;
    }
    const scale = Math.min(3, 16000 / Math.max(w, h)); // canvas tối đa ~16k px mỗi chiều
    const img = new Image();
    const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }));
    img.onload = () => {
      const c = document.createElement('canvas');
      c.width = Math.round(w * scale);
      c.height = Math.round(h * scale);
      const ctx = c.getContext('2d');
      ctx.scale(scale, scale);
      ctx.drawImage(img, 0, 0, w, h);
      URL.revokeObjectURL(url);
      c.toBlob((blob) => {
        if (!blob) return toast('Không xuất được ảnh sơ đồ trên trình duyệt này.', 6000);
        const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `So-do-to-chuc-${new Date().toISOString().slice(0, 10)}.png` });
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 10000);
      }, 'image/png');
    };
    img.onerror = () => { URL.revokeObjectURL(url); toast('Không xuất được ảnh sơ đồ trên trình duyệt này.', 6000); };
    img.src = url;
  }

  /* ---- danh sách: thu / mở nhánh, mở hồ sơ ---- */
  stage.onclick = (ev) => {
    const tg = ev.target.closest('.org-li-tg[data-tg]'); // nút của Danh sách (nút trên sơ đồ SVG xử lý riêng)
    if (tg) {
      const li = tg.closest('li');
      const closed = li.classList.toggle('closed');
      tg.textContent = closed ? '+' : '−';
      tg.setAttribute('aria-expanded', String(!closed));
      return;
    }
    const card = ev.target.closest('.org-li-card[data-id]');
    if (card) {
      if (!canOpen()) return toast('Vai trò của bạn không mở được hồ sơ nhân sự.');
      openEmployee(card.dataset.id, pctx);
    }
  };

  /* ---- tải dữ liệu ---- */
  const fillSelect = (sel, items, cur, label) => {
    sel.innerHTML = `<option value="">${esc(label)}</option>${items.map((x) => `<option value="${esc(x)}"${x === cur ? ' selected' : ''}>${esc(x)}</option>`).join('')}`;
  };
  async function reload() {
    try {
      st.emps = (await get('/api/employees')).data || [];
      st.error = '';
    } catch (e) {
      st.emps = [];
      st.error = e.status === 403 ? 'Vai trò của bạn không xem được danh bạ nhân sự.' : e.message;
    }
    pctx.st.employees = st.emps;
    st.model = buildOrgModel(st.emps);
    st.colors = colorMap(st.model.depts);
    if (!st.model.depts.includes(st.dept)) st.dept = '';
    if (!st.model.bus.includes(st.bu)) st.bu = '';
    fillSelect($t('orgDept'), st.model.depts, st.dept, 'Mọi phòng ban');
    fillSelect($t('orgBu'), st.model.bus, st.bu, 'Mọi BU');
    // Tổ chức nhỏ: mở hết; lớn: mở 2 cấp đầu.
    if (st.model.count > 80) for (const n of st.model.nodes) n._expanded = n._virtual || n.parentId === ROOT || n.parentId === NOMGR && n._expanded;
    applyFlags();
    drawWarn();
    drawLegend();
    await draw({ fit: 'all' });
  }

  wireXlsx(toolbar, reload);
  await reload();
}
