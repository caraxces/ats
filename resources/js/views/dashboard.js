/* Tổng quan — chuyển từ viewDash của app cũ (index.html:1777-1841). Số liệu do server tính theo quyền người xem. */
import { get, post } from '../core/api.js';
import { dayDiff } from '../core/dates.js';
import { $, esc, fmtDate, submitting, toast } from '../core/dom.js';

function bars(title, rows) {
  const max = Math.max(1, ...rows.map((r) => r[1]));
  return `<div class="panel"><h4>${esc(title)}</h4>
    ${rows.length && rows.some((r) => r[1]) ? rows.map(([k, v]) => `<div style="margin:8px 0">
      <div style="display:flex;justify-content:space-between;font-size:13px"><span>${esc(k)}</span><b>${v}</b></div>
      <div class="bar"><i style="width:${Math.round((v / max) * 100)}%"></i></div></div>`).join('')
    : '<div class="empty">Chưa có dữ liệu</div>'}</div>`;
}

const tile = (n, label, warn = false) => `<div class="sum tile">
  <b class="${warn && n ? 'danger' : ''}">${esc(n)}</b><span>${esc(label)}</span></div>`;

/** Thứ tự & nhãn ô số liệu như app cũ; ô nào server không trả (thiếu quyền) thì không hiện. */
const TILES = [
  ['employees_working', 'Nhân sự đang làm'],
  ['employees_probation', 'Đang thử việc'],
  ['jobs_open', 'Vị trí đang tuyển'],
  ['candidates_active', 'Ứng viên đang xử lý'],
  ['offers_sent', 'Offer chờ phản hồi'],
  ['contracts_expiring', 'HĐ hết hạn ≤30 ngày', true],
  ['leave_pending', 'Đơn nghỉ chờ duyệt', true],
  ['time_to_hire_days', 'Thời gian tuyển TB'],
];

const PANELS = [
  ['by_department', 'Nhân sự theo phòng ban'],
  ['by_stage', 'Ứng viên theo vòng'],
  ['by_source', 'Nguồn ứng viên'],
  ['offers', 'Tỉ lệ nhận offer'],
];

function remindersHTML(d) {
  if (!d.can.see_reminders) return '';
  if (!d.reminders.length) {
    return '<div class="panel" style="margin-bottom:14px"><b>Không có việc nào quá hạn.</b> <span class="meta">Hệ thống tự quét mỗi sáng 8h.</span></div>';
  }
  const more = d.reminders_open - d.reminders.length;
  return `<div class="panel reminders" style="margin-bottom:14px">
    <h4>Việc cần xử lý (${d.reminders_open})</h4>
    ${d.reminders.map((n) => `<div class="reminder">
      <span class="tag">${esc(n.kind_label)}</span>
      <div style="flex:1;min-width:0"><b>${esc(n.title)}</b><div class="meta">${esc(n.body || '')}</div></div>
      ${n.due_date ? `<span class="tag ${dayDiff(n.due_date) < 0 ? 'warn' : 'soon'}">${esc(fmtDate(n.due_date))}</span>` : ''}
      ${d.can.resolve ? `<button class="btn sm" data-done="${esc(n.id)}">Đã xử lý</button>` : ''}</div>`).join('')}
    ${more > 0 ? `<div class="meta" style="margin-top:8px">… và ${more} việc khác (xử lý xong các việc trên sẽ hiện tiếp).</div>` : ''}
  </div>`;
}

export async function renderDashboard(view, toolbar) {
  const load = async () => {
    const d = await get('/api/dashboard');
    toolbar.innerHTML = `<span class="meta">Số liệu cập nhật theo thời gian thực từ dữ liệu đang dùng.</span>
      <span class="spacer"></span>${d.can.refresh ? '<button class="btn" id="dashRefresh">Quét nhắc việc ngay</button>' : ''}`;

    const tiles = TILES.filter(([k]) => k in d.tiles).map(([k, label, warn]) => {
      const v = d.tiles[k];
      return tile(k === 'time_to_hire_days' ? (v == null ? '–' : `${v} ngày`) : v, label, warn);
    });
    const panels = PANELS.filter(([k]) => k in d.panels).map(([k, title]) => bars(title, d.panels[k]));

    view.innerHTML = `${remindersHTML(d)}
      ${tiles.length ? `<div class="summary" style="flex-wrap:wrap">${tiles.join('')}</div>` : ''}
      ${panels.length ? `<div class="cards" style="margin-top:14px">${panels.join('')}</div>` : ''}
      ${!tiles.length && !d.can.see_reminders ? '<div class="empty">Vai trò của bạn chưa được xem số liệu tổng quan nào.</div>' : ''}`;

    if ($('dashRefresh')) {
      $('dashRefresh').onclick = () => submitting($('dashRefresh'), async () => {
        try { const r = await post('/api/reminders/refresh'); toast(r.message); await load(); } catch (e) { toast(e.message, 6000); }
      });
    }
    view.querySelectorAll('[data-done]').forEach((b) => {
      b.onclick = () => submitting(b, async () => {
        try { await post(`/api/reminders/${b.dataset.done}/done`); toast('Đã đánh dấu xử lý'); await load(); } catch (e) { toast(e.message, 6000); }
      });
    });
  };
  await load();
}
