/*
 * Nghỉ phép — chuyển từ viewLeave / decideLeave / leaveForm / balanceEditor của app cũ (index.html:1843-1980).
 * Phạm vi dữ liệu, ai được sửa/duyệt đơn nào, số ngày > 0… do server kiểm (LeaveController); ở đây chỉ ẩn/hiện.
 */
import { del, get, patch, post, put, qs } from '../core/api.js';
import { today } from '../core/dates.js';
import { $, closeAll, confirmBox, esc, fmtDate, fmtDateTime, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { wireXlsx, xlsxBar } from '../core/excel.js';
import { fieldsHTML, readFields } from '../core/forms.js';
import { connectGoogle, consumeGoogleReturn } from '../core/google.js';
import { perm } from '../core/session.js';

export const READY = true;

/** Số ngày làm việc từ a tới b (tính cả hai đầu), bỏ thứ 7 và chủ nhật — workDays() của app cũ. Theo lịch máy. */
export function workDays(a, b) {
  let n = 0;
  const x = new Date(String(a).slice(0, 10) + 'T00:00:00');
  const y = new Date(String(b).slice(0, 10) + 'T00:00:00');
  for (const dte = new Date(x); dte <= y; dte.setDate(dte.getDate() + 1)) {
    const w = dte.getDay();
    if (w !== 0 && w !== 6) n++;
  }
  return n;
}

/** Ngày yyyy-mm-dd → dd/mm/yyyy theo lịch máy (không lệch ngày ở múi giờ âm). */
const d = (s) => (s ? fmtDate(String(s).slice(0, 10) + 'T00:00:00') : '');
const num = (n) => (n == null ? '' : String(Number(n)));
const statusTag = (l) => `<span class="tag ${l.status === 'approved' ? 'ok' : l.status === 'rejected' ? 'warn' : 'soon'}">${esc(l.status_label)}</span>`;
const errToast = (err) => toast(err.message || 'Có lỗi, thử lại.', 6000);

export async function renderLeave(view, toolbar) {
  consumeGoogleReturn(); // quay về từ màn hình cấp quyền Google (đồng bộ Sheet)
  let st = null; // payload GET /api/leave-requests
  let q = '';
  let tab = null; // queue | all | annual | sheet
  const f = { status: '', month: '', dept: '', type: '', source: '' };

  const load = async () => {
    st = await get('/api/leave-requests');
    if (!tab) tab = st.queue.length ? 'queue' : 'all';
    if (tab === 'sheet' && !st.can.sheet) tab = 'all';
    drawToolbar();
    draw();
  };

  const drawToolbar = () => {
    toolbar.innerHTML = `<input type="search" id="lvQ" placeholder="Tìm theo tên, lý do, email..." value="${esc(q)}">
      <span class="spacer"></span>
      ${st.can.types ? '<button class="btn" id="lvTypes">Loại nghỉ</button>' : ''}
      ${st.can.balances ? '<button class="btn" id="lvBal">Hạn mức phép</button>' : ''}
      ${st.can.create ? '<button class="btn primary" id="lvNew">+ Đơn nghỉ</button>' : ''}
      ${xlsxBar('leave', { module: 'leave', importable: false })}`;
    $('lvQ').oninput = (e) => { q = e.target.value; if (tab === 'queue' || tab === 'all') draw(); };
    if ($('lvNew')) $('lvNew').onclick = () => leaveForm(st, null, load);
    if ($('lvBal')) $('lvBal').onclick = () => balanceEditor(st);
    if ($('lvTypes')) $('lvTypes').onclick = () => typesEditor(load);
    wireXlsx(toolbar, load);
  };

  const hit = (l) => {
    const s = q.toLowerCase().trim();
    if (s && ![l.employee_name || '(chưa gán nhân sự)', l.reason || '', l.submitter_email || '', ...(l.approver_emails || [])]
      .join(' ').toLowerCase().includes(s)) return false;
    if (f.status && tab === 'all' && l.status !== f.status) return false;
    if (f.month && !String(l.start_date).startsWith(f.month)) return false;
    if (f.dept && (l.department || '') !== f.dept) return false;
    if (f.type && l.type_key !== f.type) return false;
    if (f.source && l.source !== f.source) return false;
    return true;
  };

  const filterBar = (rows) => {
    const months = [...new Set(rows.map((l) => String(l.start_date).slice(0, 7)))].sort().reverse();
    const depts = [...new Set(rows.map((l) => l.department).filter(Boolean))].sort();
    const types = st.types.filter((t) => rows.some((l) => l.type_key === t.key));
    const sel = (k, label, opts) => `<label class="lv-f"><span>${esc(label)}</span><select data-f="${k}">
      <option value="">Tất cả</option>${opts.map(([v, t]) => `<option value="${esc(v)}"${f[k] === v ? ' selected' : ''}>${esc(t)}</option>`).join('')}</select></label>`;
    return `<div class="lv-filters">
      ${tab === 'all' ? sel('status', 'Trạng thái', Object.entries(st.statuses)) : ''}
      ${sel('month', 'Tháng', months.map((m) => [m, `${m.slice(5, 7)}/${m.slice(0, 4)}`]))}
      ${sel('dept', 'Phòng ban', depts.map((x) => [x, x]))}
      ${sel('type', 'Loại', types.map((t) => [t.key, t.label]))}
      ${sel('source', 'Nguồn', Object.entries(st.sources || { app: 'Ứng dụng', form: 'Form' }))}</div>`;
  };

  const table = (rows, actions) => `<div class="tbl-wrap"><table class="grid lv-list"><thead><tr><th>Nhân sự</th><th>Loại</th><th>Thời gian</th><th>Ngày</th>
      <th>Trạng thái</th><th>Người duyệt</th>${actions ? '<th></th>' : ''}</tr></thead>
    <tbody>${rows.map((l) => `<tr data-leave="${esc(l.id)}" tabindex="0">
      <td><b>${esc(l.employee_name || '(chưa gán nhân sự)')}</b>${l.department ? `<div class="meta">${esc(l.department)}</div>` : ''}</td>
      <td>${esc(l.type_label)}${l.source === 'form' ? ' <span class="tag lv-src">Form</span>' : ''}</td>
      <td class="lv-when">${esc(when(l))}</td>
      <td>${esc(num(l.days))}${parts(l) ? `<div class="meta">${esc(parts(l))}</div>` : ''}</td>
      <td>${statusTag(l)}${l.sheet?.writeback_error ? ' <span class="tag warn" title="' + esc(l.sheet.writeback_error) + '">Chưa ghi Sheet</span>' : ''}</td>
      <td>${esc(l.approver_name)}${!l.approver_name && l.approver_emails?.length ? `<div class="meta">${esc(l.approver_emails.join(', '))}</div>` : ''}</td>
      ${actions ? `<td class="lv-act">${l.can_decide ? `<button class="btn sm" data-ok="${esc(l.id)}">Duyệt</button>
        <button class="btn sm danger" data-no="${esc(l.id)}">Từ chối</button>` : ''}</td>` : ''}</tr>`).join('')}</tbody></table></div>`;

  const draw = () => {
    const sum = st.summary;
    view.innerHTML = `
      ${sum ? `<div class="summary">
        <div class="sum tile"><b>${esc(num(sum.left))}</b><span>Phép năm còn lại (${esc(sum.year)})</span></div>
        <div class="sum tile"><b>${esc(num(sum.used))}</b><span>Đã dùng</span></div>
        <div class="sum tile"><b>${esc(sum.my_pending)}</b><span>Đơn của tôi chờ duyệt</span></div>
      </div>`
      : `<div class="panel lv-warn">Tài khoản của bạn chưa gắn với hồ sơ nhân sự nào — HR vào tab <b>Phân quyền</b> để gắn,
          khi đó mới tạo được đơn nghỉ cho chính mình.</div>`}
      <div class="subnav lv-tabs">
        ${st.can.approve ? `<button data-tab="queue" class="${tab === 'queue' ? 'on' : ''}">Chờ tôi duyệt (${st.queue.length})</button>` : ''}
        <button data-tab="all" class="${tab === 'all' ? 'on' : ''}">Tất cả đơn (${st.data.length})</button>
        <button data-tab="annual" class="${tab === 'annual' ? 'on' : ''}">Tổng hợp phép năm</button>
        ${st.can.sheet ? `<button data-tab="sheet" class="${tab === 'sheet' ? 'on' : ''}">Đồng bộ Google Form</button>` : ''}
      </div>
      <div id="lvBody"></div>`;
    view.querySelectorAll('[data-tab]').forEach((b) => { b.onclick = () => { tab = b.dataset.tab; draw(); }; });
    // Tab tổng hợp có ô tìm và nút xuất riêng.
    if ($('lvQ')) $('lvQ').hidden = tab === 'annual';
    toolbar.querySelectorAll('.xlsx-bar').forEach((b) => { b.style.display = tab === 'annual' ? 'none' : ''; });
    const body = $('lvBody');
    if (tab === 'sheet') return renderSheetPanel(body, load);
    if (tab === 'annual') return renderAnnualPanel(body, st.year);

    const src = tab === 'queue' ? st.queue : st.data;
    const rows = src.filter(hit);
    body.innerHTML = `${filterBar(src)}
      ${tab === 'queue' ? `<p class="meta lv-hint">Đơn chờ bạn duyệt: cấp dưới trực tiếp, và đơn từ Google Form ghi email của bạn ở ô "Email cấp quản lý duyệt"${st.can.pick_employee ? ' (HR thấy mọi đơn chờ)' : ''}.</p>` : ''}
      ${rows.length ? table(rows, tab === 'queue')
        : `<div class="empty">${src.length ? 'Không có đơn phù hợp.' : tab === 'queue' ? 'Không có đơn nào chờ bạn duyệt.' : 'Chưa có đơn nghỉ nào.'}</div>`}`;

    body.querySelectorAll('[data-f]').forEach((s) => { s.onchange = () => { f[s.dataset.f] = s.value; draw(); }; });
    body.querySelectorAll('[data-ok]').forEach((b) => { b.onclick = (e) => { e.stopPropagation(); decide(b, b.dataset.ok, 'approved', load); }; });
    body.querySelectorAll('[data-no]').forEach((b) => { b.onclick = (e) => { e.stopPropagation(); decide(b, b.dataset.no, 'rejected', load); }; });
    body.querySelectorAll('[data-leave]').forEach((tr) => {
      const open = () => {
        const l = st.data.find((x) => x.id === tr.dataset.leave) || st.queue.find((x) => x.id === tr.dataset.leave);
        if (!l) return;
        if (st.can.pick_employee) return leaveForm(st, l, load); // HR mở mọi đơn
        if (l.source === 'form' || !st.my_employee_id || l.employee_id !== st.my_employee_id || l.status !== 'pending') return leaveInfo(st, l, load);
        leaveForm(st, l, load);
      };
      tr.onclick = open;
      tr.onkeydown = (e) => { if (e.key === 'Enter') open(); };
    });
  };

  await load();
}

/* ---------- hiển thị đơn ---------- */

/** "02/11/2026 08:00 → 03/11/2026 17:00" (giờ chỉ có ở đơn từ Form). */
function when(l) {
  const a = d(l.start_date) + (l.start_time ? ' ' + l.start_time : '');
  const b = d(l.end_date) + (l.end_time ? ' ' + l.end_time : '');
  return a === b ? a : `${a} → ${b}`;
}

/** Hưởng lương / không lương / công tác / làm thêm / quyền lợi phụ nữ. */
function parts(l) {
  const x = [];
  if (l.paid_days != null && (l.unpaid_days || l.paid_days !== l.days)) x.push(`HL ${num(l.paid_days)}`);
  if (l.unpaid_days) x.push(`KL ${num(l.unpaid_days)}`);
  if (l.trip_days) x.push(`CT ${num(l.trip_days)}`);
  if (l.ot_hours) x.push(`LTG ${num(l.ot_hours)}h${l.ot_pay ? ' · ' + l.ot_pay.replace(/\s+/g, ' ') : ''}`);
  if (l.women_benefit) x.push(l.women_benefit);
  if (l.hr_paid_days != null && l.hr_paid_days !== (l.paid_days ?? l.days)) x.push(`HR tính ${num(l.hr_paid_days)}`);
  return x.join(' · ');
}

const dmyhm = (iso) => (iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)} ${iso.slice(11, 16)}` : '');

/** Khối chi tiết đơn từ Google Form (chỉ đọc). */
function formInfo(l) {
  if (l.source !== 'form') return '';
  const row = (k, v) => (v || v === 0 ? `<div><span>${esc(k)}</span><b>${esc(v)}</b></div>` : '');
  return `<div class="lv-form-info"><div class="lv-form-title"><span class="tag lv-src">Form</span> Gửi qua Google Form lúc ${esc(dmyhm(l.submitted_at))}
      ${l.sheet ? `<span class="meta"> · tab "${esc(l.sheet.tab)}" dòng ${esc(l.sheet.row)}</span>` : ''}</div>
    <div class="lv-kv">
      ${row('Thời gian', when(l))}
      ${row('Loại trên Form', l.paid_kind)}
      ${row('Hưởng lương', l.paid_days != null ? num(l.paid_days) + ' ngày' : '')}
      ${row('Không lương', l.unpaid_days ? num(l.unpaid_days) + ' ngày' : '')}
      ${row('HR chốt (sổ Data AL)', l.hr_paid_days != null ? `hưởng lương ${num(l.hr_paid_days)} · không lương ${num(l.hr_unpaid_days ?? 0)} ngày` : '')}
      ${row('Ghi chú HR', l.hr_adjust_note)}
      ${row('Lý do không lương', l.unpaid_reason)}
      ${row('Công tác', l.trip_days ? num(l.trip_days) + ' ngày' : '')}
      ${row('Lý do công tác', l.trip_reason)}
      ${row('Làm thêm giờ', l.ot_hours ? `${num(l.ot_hours)} giờ` : '')}
      ${row('Loại làm thêm', l.ot_kind)}
      ${row('Hình thức trả', l.ot_pay)}
      ${row('Quyền lợi phụ nữ', l.women_benefit)}
      ${row('Lý do khác', l.other_reason)}
      ${row('Email người gửi', l.submitter_email)}
      ${row('Quản lý duyệt', (l.approver_emails || []).join(', '))}
    </div>
    ${l.sheet?.writeback_error ? `<p class="msg err">Chưa ghi được kết quả lên Sheet: ${esc(l.sheet.writeback_error)} — hệ thống sẽ thử lại ở lần đồng bộ sau.</p>` : ''}</div>`;
}

/** Xem đơn (người không sửa được: quản lý xem đơn cấp dưới, đơn từ Form…), kèm nút duyệt nếu được. */
function leaveInfo(st, l, reload) {
  const decided = l.approver_name
    ? `<p class="meta lv-decided">${esc(l.status_label)} bởi ${esc(l.approver_name)}${l.decided_at ? ' · ' + esc(dmyhm(l.decided_at)) : ''}${l.decision_note ? ' — ' + esc(l.decision_note) : ''}</p>` : '';
  openModal('Đơn nghỉ', `${decided}
    <div class="lv-kv lv-kv-main">
      <div><span>Nhân sự</span><b>${esc(l.employee_name || '')}</b></div>
      <div><span>Loại</span><b>${esc(l.type_label)}</b></div>
      <div><span>Số ngày</span><b>${esc(num(l.days))}</b></div>
      <div><span>Trạng thái</span><b>${esc(l.status_label)}</b></div>
      ${l.reason ? `<div class="lv-wide"><span>Lý do</span><b>${esc(l.reason)}</b></div>` : ''}
    </div>${formInfo(l)}
    <div class="actions"><button class="btn" id="liClose">Đóng</button>
      ${l.can_decide ? `<button class="btn danger" id="liNo">Từ chối</button><button class="btn primary" id="liOk">Duyệt</button>` : ''}</div>`);
  $('liClose').onclick = closeAll;
  if ($('liOk')) $('liOk').onclick = () => decide($('liOk'), l.id, 'approved', reload);
  if ($('liNo')) $('liNo').onclick = () => decide($('liNo'), l.id, 'rejected', reload);
}

/** Duyệt ngay; từ chối thì hỏi lý do (không bắt buộc) — bấm Huỷ là thôi (app cũ). */
async function decide(button, id, status, reload) {
  const send = async (note) => {
    try {
      const r = await post(`/api/leave-requests/${id}/decide`, { status, note });
      closeAll(); toast(r.message);
    } catch (err) {
      errToast(err);
      if (err.status !== 409) return;
      closeAll();
    }
    await reload();
  };
  if (status === 'approved') return submitting(button, () => send(null));

  openModal('Từ chối đơn nghỉ', `<form id="lvRej" novalidate>
    <div class="field"><label for="lvRejNote">Lý do từ chối (không bắt buộc)</label><textarea id="lvRejNote" rows="3"></textarea></div>
    <div class="actions"><button type="button" class="btn" id="lvRejCancel">Huỷ</button>
      <button class="btn danger" id="lvRejOk">Từ chối</button></div></form>`);
  $('lvRejCancel').onclick = closeAll;
  $('lvRej').onsubmit = (e) => {
    e.preventDefault();
    submitting($('lvRejOk'), () => send($('lvRejNote').value.trim() || null));
  };
}

function leaveForm(st, l, reload) {
  const isEdit = !!l;
  const spec = [
    ...(st.can.pick_employee ? [{ k: 'employee_id', label: 'Nhân sự *', type: 'select', opts: [['', '— chọn —']] }] : []),
    { k: 'type_key', label: 'Loại nghỉ', type: 'select', opts: st.types.map((t) => [t.key, t.label]) },
    { k: 'start_date', label: 'Từ ngày *', type: 'date' },
    { k: 'end_date', label: 'Đến ngày *', type: 'date' },
    { k: 'days', label: 'Số ngày (tự tính, sửa được)', type: 'number', step: '0.5' },
    { k: 'reason', label: 'Lý do', type: 'textarea', wide: true, rows: 3 },
    ...(st.can.pick_employee && isEdit ? [{ k: 'status', label: 'Trạng thái', type: 'select', opts: Object.entries(st.statuses) }] : []),
  ];
  const values = l || { employee_id: st.my_employee_id || '', type_key: 'annual', start_date: today(), end_date: today(), days: 1, status: 'pending' };
  const canSave = isEdit ? (st.can.pick_employee ? perm('leave', 'edit') : l.can_edit) : st.can.create;
  const decided = isEdit && l.approver_name
    ? `<p class="meta lv-decided">${esc(l.status_label)} bởi ${esc(l.approver_name)}${l.decided_at ? ' · ' + esc(fmtDateTime(l.decided_at)) : ''}${l.decision_note ? ' — ' + esc(l.decision_note) : ''}</p>` : '';

  openModal(isEdit ? 'Sửa đơn nghỉ' : 'Tạo đơn nghỉ', `<form id="lvForm" novalidate>${decided}${isEdit ? formInfo(l) : ''}
    <div class="row2">${fieldsHTML(spec, values, 'm')}</div>
    <div class="actions">
      ${isEdit && st.can.delete ? '<button type="button" class="btn danger" id="lvDel">Xoá</button><span class="spacer"></span>' : ''}
      <button type="button" class="btn" id="lvCancel">Huỷ</button>
      ${canSave ? `<button class="btn primary" id="lvSave">${isEdit ? 'Lưu' : 'Gửi đơn'}</button>` : ''}</div></form>`);

  const form = $('lvForm');
  if (!canSave) form.querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });
  if (st.can.pick_employee) fillEmployees($('m_employee_id'), values.employee_id);

  const sd = $('m_start_date'), ed = $('m_end_date'), dd = $('m_days');
  const recalc = () => { if (sd.value && ed.value && ed.value >= sd.value) dd.value = workDays(sd.value, ed.value); };
  sd.onchange = recalc; ed.onchange = recalc;

  $('lvCancel').onclick = closeAll;
  if ($('lvDel')) {
    $('lvDel').onclick = async () => {
      if (!(await confirmBox('Xoá đơn nghỉ', `Xoá đơn nghỉ của ${l.employee_name || 'nhân sự'} (${d(l.start_date)} – ${d(l.end_date)})?`, { ok: 'Xoá', danger: true }))) return;
      try { await del(`/api/leave-requests/${l.id}`); toast('Đã xoá đơn nghỉ'); } catch (err) { errToast(err); }
      reload();
    };
  }
  form.onsubmit = (e) => {
    e.preventDefault();
    if (!canSave) return;
    const o = readFields(spec, 'm', form);
    if (o.start_date && o.end_date && o.end_date < o.start_date) return toast('Ngày kết thúc phải sau ngày bắt đầu');
    submitting($('lvSave'), async () => {
      try {
        const r = isEdit ? await patch(`/api/leave-requests/${l.id}`, o) : await post('/api/leave-requests', o);
        closeAll(); toast(r.message); reload();
      } catch (err) {
        showFieldErrors(form, err, 'm_');
        const keys = Object.keys(err.errors);
        // Lỗi không gắn với ô nào đang hiện (vd chưa gắn hồ sơ, số ngày, quyền) → báo bằng toast.
        if (!keys.length || keys.some((k) => !form.querySelector(`#m_${CSS.escape(k)}`))) toast(err.first(keys[0]) || err.message, 6000);
      }
    });
  };
}

/** Ô chọn nhân sự cho HR: người chưa nghỉ việc (như app cũ) + người đang gán của đơn (nếu đã nghỉ). */
async function fillEmployees(select, current) {
  try {
    const list = (await get('/api/employee-options')).data;
    const opts = list.filter((e) => e.status !== 'left' || e.id === current);
    select.classList.remove('odd-val');
    select.innerHTML = '<option value="">— chọn —</option>' + opts.map((e) => `<option value="${esc(e.id)}"${e.id === current ? ' selected' : ''}>
      ${esc(e.full_name)}${e.employee_code ? ' (' + esc(e.employee_code) + ')' : ''}${e.status === 'left' ? ' — đã nghỉ' : ''}</option>`).join('');
  } catch (err) { errToast(err); }
}

/* ---------- Hạn mức phép (HR) ---------- */

function balanceEditor(st) {
  const now = st.year;
  const years = [now - 1, now, now + 1];
  openModal('Hạn mức phép', `<div class="lv-bal-bar">
      <div class="field"><label for="blYear">Năm</label><select id="blYear">${years.map((y) => `<option value="${y}"${y === now ? ' selected' : ''}>${y}</option>`).join('')}</select></div>
      <div class="field"><label for="blType">Loại nghỉ</label><select id="blType">${st.types.map((t) => `<option value="${esc(t.key)}"${t.key === 'annual' ? ' selected' : ''}>${esc(t.label)}</option>`).join('')}</select></div>
    </div>
    <div id="blBody"><p class="empty">Đang tải...</p></div>`);
  const canEdit = st.can.balances_edit;

  const show = async () => {
    const host = $('blBody');
    if (!host) return;
    let r;
    try { r = await get('/api/leave-balances' + qs({ year: $('blYear').value, type_key: $('blType').value })); } catch (err) { host.innerHTML = `<p class="empty">${esc(err.message)}</p>`; return; }
    if (!$('blBody')) return; // đã đóng modal
    host.innerHTML = `<p class="meta">Ô trống = dùng mặc định của loại nghỉ (${esc(num(r.default_days))} ngày). "Đã dùng" = tổng số ngày các đơn đã duyệt có ngày bắt đầu trong năm ${esc(r.year)}.</p>
      <div class="tbl-wrap"><table class="grid lv-bal"><thead><tr><th>Nhân sự</th><th>${esc(r.type_label)} (ngày)</th><th>Đã dùng</th><th>Còn lại</th></tr></thead><tbody>
      ${r.data.map((e) => `<tr><td>${esc(e.full_name)}${e.status === 'left' ? ' <span class="tag">đã nghỉ</span>' : ''}</td>
        <td><input type="number" step="0.5" min="0" data-bal="${esc(e.employee_id)}" value="${esc(num(e.total))}"${canEdit ? '' : ' disabled'}></td>
        <td>${esc(num(e.used))}</td><td class="${e.left < 0 ? 'lv-neg' : ''}">${esc(num(e.left))}</td></tr>`).join('')}
      </tbody></table></div>
      <div class="actions"><button class="btn" id="blCancel">Đóng</button>${canEdit ? '<button class="btn primary" id="blSave">Lưu</button>' : ''}</div>`;
    $('blCancel').onclick = closeAll;
    if (!$('blSave')) return;
    $('blSave').onclick = () => submitting($('blSave'), async () => {
      const rows = [...host.querySelectorAll('[data-bal]')].map((i) => ({ employee_id: i.dataset.bal, days_total: Number(i.value || 0) }));
      try {
        const res = await put('/api/leave-balances', { year: r.year, type_key: r.type_key, rows });
        closeAll(); toast(res.message);
      } catch (err) { errToast(err); }
    });
  };
  $('blYear').onchange = show;
  $('blType').onchange = show;
  show();
}

/* ---------- Danh mục loại nghỉ (HR) ---------- */

async function typesEditor(reload) {
  let types = [];
  const canCreate = perm('leave', 'create'), canEdit = perm('leave', 'edit'), canDel = perm('leave', 'delete');
  const row = (t) => `<tr data-type="${esc(t.key)}">
    <td><code>${esc(t.key)}</code></td>
    <td><input data-f="label" value="${esc(t.label)}"${canEdit ? '' : ' disabled'}></td>
    <td><select data-f="paid"${canEdit ? '' : ' disabled'}><option value="1"${t.paid ? ' selected' : ''}>Có</option><option value="0"${t.paid ? '' : ' selected'}>Không</option></select></td>
    <td><input data-f="default_days" type="number" step="0.5" min="0" value="${esc(num(t.default_days))}"${canEdit ? '' : ' disabled'}></td>
    <td><input data-f="sort_order" type="number" step="1" min="0" value="${esc(t.sort_order)}"${canEdit ? '' : ' disabled'}></td>
    <td class="lv-act">${canEdit ? '<button class="btn sm" data-save>Lưu</button>' : ''}${canDel ? ' <button class="btn sm danger" data-del>Xoá</button>' : ''}</td></tr>`;
  const read = (tr) => ({
    label: tr.querySelector('[data-f=label]').value.trim(),
    paid: tr.querySelector('[data-f=paid]').value === '1',
    default_days: tr.querySelector('[data-f=default_days]').value === '' ? null : Number(tr.querySelector('[data-f=default_days]').value),
    sort_order: tr.querySelector('[data-f=sort_order]').value === '' ? null : Number(tr.querySelector('[data-f=sort_order]').value),
  });

  const draw = () => {
    openModal('Loại nghỉ', `<p class="meta">Mã loại dùng trong đơn và file Excel; không đổi được sau khi tạo. Loại đã có đơn hoặc hạn mức thì không xoá được.</p>
      <div class="tbl-wrap"><table class="grid lv-types"><thead><tr><th>Mã</th><th>Tên</th><th>Có lương</th><th>Ngày mặc định</th><th>Thứ tự</th><th></th></tr></thead>
      <tbody>${types.map(row).join('')}</tbody></table></div>
      ${canCreate ? `<form id="ltNew" class="lv-type-new" novalidate>
        <div class="field"><label for="lt_key">Mã mới</label><input id="lt_key" placeholder="vd: study"></div>
        <div class="field"><label for="lt_label">Tên</label><input id="lt_label" placeholder="vd: Nghỉ đi học"></div>
        <div class="field"><label for="lt_default_days">Ngày mặc định</label><input id="lt_default_days" type="number" step="0.5" min="0"></div>
        <button class="btn" id="ltAdd">+ Thêm</button></form>` : ''}
      <div class="actions"><button class="btn" id="ltClose">Đóng</button></div>`);
    $('ltClose').onclick = () => { closeAll(); reload(); };
    $('mBody').querySelectorAll('tr[data-type]').forEach((tr) => {
      const key = tr.dataset.type;
      const s = tr.querySelector('[data-save]');
      if (s) s.onclick = () => submitting(s, async () => {
        try { await patch(`/api/leave-types/${encodeURIComponent(key)}`, read(tr)); toast('Đã lưu loại nghỉ'); } catch (err) { errToast(err); }
      });
      const x = tr.querySelector('[data-del]');
      if (x) x.onclick = () => submitting(x, async () => {
        try { await del(`/api/leave-types/${encodeURIComponent(key)}`); types = types.filter((t) => t.key !== key); toast('Đã xoá loại nghỉ'); draw(); } catch (err) { errToast(err); }
      });
    });
    if ($('ltNew')) {
      $('ltNew').onsubmit = (e) => {
        e.preventDefault();
        submitting($('ltAdd'), async () => {
          const dv = $('lt_default_days').value;
          try {
            const r = await post('/api/leave-types', { key: $('lt_key').value, label: $('lt_label').value, default_days: dv === '' ? null : Number(dv) });
            types.push(r.data); toast('Đã thêm loại nghỉ'); draw();
          } catch (err) { showFieldErrors($('ltNew'), err, 'lt_'); if (!Object.keys(err.errors).length) errToast(err); }
        });
      };
    }
  };

  try { types = (await get('/api/leave-types')).data; } catch (err) { return errToast(err); }
  draw();
}

/* ---------- Đồng bộ Google Form / Sheet (HR) ---------- */

const ROW_FILTERS = [['attention', 'Cần xử lý'], ['writeback', 'Ghi Sheet lỗi'], ['ignored', 'Bỏ qua'], ['removed', 'Đã xoá khỏi Sheet'], ['imported', 'Đã nhập'], ['all', 'Tất cả']];
let rowFilter = 'attention';

async function renderSheetPanel(host, reloadLeave) {
  host.innerHTML = '<p class="empty">Đang tải...</p>';
  let sh;
  try { sh = await get('/api/leave-sheet'); } catch (err) { host.innerHTML = `<div class="msg err">${esc(err.message)}</div>`; return; }
  const c = sh.config, s = sh.state || {}, u = sh.sync_user;
  const ready = !!c.spreadsheet_id && !!u?.sheets;
  const edit = sh.can_edit;
  const google = !u
    ? '<span class="tag warn">Chưa chọn tài khoản đồng bộ</span>'
    : `<b>${esc(u.google_email || u.email)}</b> ${u.sheets ? '<span class="tag ok">Có quyền Sheets</span>' : '<span class="tag warn">Chưa cấp quyền Sheets</span>'}
       ${c.notify_managers || c.notify_employee ? (u.gmail ? ' <span class="tag ok">Gửi thư Gmail</span>' : ' <span class="tag warn">Chưa cấp quyền Gmail</span>') : ''}
       ${u.is_me ? '' : `<span class="meta"> (của ${esc(u.name || u.email)})</span>`}`;
  const last = s.last_run_at
    ? `${esc(dmyhm(new Date(s.last_run_at).toLocaleString('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh' }).replace(' ', 'T')))}
       ${s.ok ? '<span class="tag ok">Thành công</span>' : '<span class="tag warn">Lỗi</span>'}
       ${s.message ? `<div class="msg err">${esc(s.message)}</div>` : ''}
       ${s.new != null ? `<div class="meta">${esc(s.new)} mới · ${esc(s.updated ?? 0)} cập nhật · ${esc(s.unmatched ?? 0)} chưa khớp · ${esc(s.errors ?? 0)} lỗi · ${esc(s.removed ?? 0)} bị xoá khỏi Sheet${s.writeback_failed ? ` · ${esc(s.writeback_failed)} ghi Sheet lỗi` : ''}</div>` : ''}`
    : '<span class="meta">Chưa đồng bộ lần nào</span>';

  host.innerHTML = `<div class="panel lv-sync">
      <div class="lv-sync-head"><h3>Đồng bộ đơn nghỉ từ Google Form</h3>
        ${c.enabled ? '<span class="tag ok">Đang bật (tự động mỗi 5 phút)</span>' : '<span class="tag">Đang tắt</span>'}</div>
      <p class="meta">Nhân viên vẫn gửi đơn qua Google Form. Hệ thống kéo đơn về; quản lý (email ở ô "Email cấp quản lý duyệt") duyệt / từ chối
        trong hệ thống; kết quả ghi ngược vào cột "${esc(sh.status_headers[0])}" trên Sheet. Đơn gửi trước mốc chuyển đổi được coi là đã duyệt qua email.</p>
      <div class="lv-kv">
        <div><span>Google Sheet</span><b>${c.spreadsheet_id ? `<a href="https://docs.google.com/spreadsheets/d/${esc(c.spreadsheet_id)}/edit" target="_blank" rel="noopener">Mở Sheet</a>` : '<span class="tag warn">Chưa cấu hình</span>'}</b></div>
        <div><span>Tab</span><b>${esc(c.tab_current)}${c.tab_history ? ' + ' + esc(c.tab_history) : ''}</b></div>
        <div><span>Mốc chuyển đổi</span><b>${esc(c.cutover_at ? dmyhm(c.cutover_at.replace(' ', 'T')) : '—')}</b></div>
        <div><span>Ghi ngược lên Sheet</span><b>${c.writeback ? 'Bật' : 'Tắt'}</b></div>
        <div><span>Thư báo</span><b>${[c.notify_managers && 'quản lý khi có đơn mới', c.notify_employee && 'nhân viên khi có kết quả'].filter(Boolean).join(', ') || 'Tắt'}</b></div>
        <div class="lv-wide"><span>Tài khoản Google đồng bộ</span><b>${google}</b></div>
        <div class="lv-wide"><span>Lần đồng bộ gần nhất</span><b>${last}</b></div>
      </div>
      <div class="row-actions">
        ${edit ? `<button class="btn primary" id="shSync"${ready ? '' : ' disabled title="Cần cấu hình Sheet và tài khoản Google có quyền Sheets"'}>Đồng bộ ngay</button>
        <button class="btn" id="shCfg">Cấu hình</button>
        <button class="btn" id="shTest"${ready ? '' : ' disabled'}>Kiểm tra kết nối</button>
        <button class="btn" id="shBal"${ready ? '' : ' disabled'}>Nhập hạn mức từ tab Annual Leave</button>` : ''}
        ${edit && !sh.me_google.sheets ? `<button class="btn" id="shConnect">Kết nối Google (quyền Sheets)</button>` : ''}
      </div>
    </div>
    <div class="summary lv-sync-counts">${Object.entries(sh.statuses).map(([k, label]) => `<div class="sum tile"><b>${esc(sh.counts[k] ?? 0)}</b><span>${esc(label)}</span></div>`).join('')}
      <div class="sum tile"><b>${esc(sh.counts.writeback_pending ?? 0)}</b><span>Chờ ghi lên Sheet</span></div></div>
    <div class="subnav lv-tabs">${ROW_FILTERS.map(([k, l]) => `<button data-rf="${k}" class="${rowFilter === k ? 'on' : ''}">${esc(l)}</button>`).join('')}</div>
    <div id="shRows"><p class="empty">Đang tải...</p></div>`;

  const refresh = () => renderSheetPanel(host, reloadLeave);
  if ($('shConnect')) $('shConnect').onclick = () => connectGoogle(c.notify_managers || c.notify_employee ? ['sheets', 'gmail'] : ['sheets'], '/leave');
  if ($('shCfg')) $('shCfg').onclick = () => sheetConfig(sh, refresh);
  if ($('shTest')) $('shTest').onclick = () => sheetTest($('shTest'));
  if ($('shBal')) $('shBal').onclick = () => balanceImport(c);
  if ($('shSync')) {
    $('shSync').onclick = () => submitting($('shSync'), async () => {
      try { const r = await post('/api/leave-sheet/sync'); toast(r.message, 6000); } catch (err) {
        errToast(err);
        if (err.body?.needs_reconnect && await confirmBox('Kết nối Google', 'Tài khoản đồng bộ cần kết nối lại Google (quyền Sheets). Mở trang kết nối?', { ok: 'Kết nối' })) return connectGoogle(['sheets'], '/leave');
      }
      await reloadLeave(); // vẽ lại cả danh sách đơn (đơn mới), vẫn ở tab đồng bộ
    });
  }
  host.querySelectorAll('[data-rf]').forEach((b) => { b.onclick = () => { rowFilter = b.dataset.rf; refresh(); }; });
  drawRows($('shRows'), edit, refresh, reloadLeave);
}

async function drawRows(host, edit, refresh, reloadLeave) {
  let rows;
  try { rows = (await get('/api/leave-sheet/rows' + qs({ status: rowFilter }))).data; } catch (err) { host.innerHTML = `<p class="empty">${esc(err.message)}</p>`; return; }
  if (!rows.length) { host.innerHTML = `<div class="empty">${rowFilter === 'attention' ? 'Không có dòng nào cần xử lý.' : 'Không có dòng nào.'}</div>`; return; }
  const tag = (r) => `<span class="tag ${r.status === 'imported' ? 'ok' : r.status === 'unmatched' || r.status === 'error' ? 'warn' : ''}">${esc(r.status_label)}</span>`;
  host.innerHTML = `<div class="tbl-wrap"><table class="grid lv-rows"><thead><tr><th>Dòng</th><th>Gửi lúc</th><th>Người gửi (trên Form)</th><th>Nghỉ</th><th>Tình trạng</th><th></th></tr></thead>
    <tbody>${rows.map((r) => `<tr>
      <td>${esc(r.tab)} <b>#${esc(r.row_number)}</b></td>
      <td>${esc(dmyhm(r.submitted_at))}</td>
      <td><b>${esc(r.emp_name || '')}</b><div class="meta">${esc([r.emp_code, r.emp_email, r.department].filter(Boolean).join(' · '))}</div></td>
      <td>${esc(r.start_date ? d(r.start_date) + (r.end_date && r.end_date !== r.start_date ? ' → ' + d(r.end_date) : '') : '')}
        <div class="meta">${esc([r.paid_kind, r.days != null ? num(r.days) + ' ngày' : ''].filter(Boolean).join(' · '))}</div></td>
      <td>${tag(r)}${r.error ? `<div class="msg err">${esc(r.error)}</div>` : ''}
        ${r.writeback_error ? `<div class="msg err">Ghi Sheet: ${esc(r.writeback_error)}</div>` : ''}
        ${r.warnings?.length ? `<div class="meta">${r.warnings.map(esc).join('<br>')}</div>` : ''}</td>
      <td class="lv-act">${edit ? [
        r.status === 'unmatched' || (r.status === 'ignored' && !r.leave_request_id) ? `<button class="btn sm" data-assign="${esc(r.id)}">Gắn nhân sự</button>` : '',
        r.status === 'unmatched' || r.status === 'error' ? `<button class="btn sm" data-ignore="${esc(r.id)}">Bỏ qua</button>` : '',
        r.status === 'ignored' ? `<button class="btn sm" data-restore="${esc(r.id)}">Khôi phục</button>` : '',
        r.writeback_pending && r.leave_request_id ? `<button class="btn sm" data-wb="${esc(r.id)}">Ghi lại lên Sheet</button>` : '',
      ].join(' ') : ''}</td></tr>`).join('')}</tbody></table></div>`;

  const act = (sel, fn) => host.querySelectorAll(`[${sel}]`).forEach((b) => {
    b.onclick = () => submitting(b, async () => { try { await fn(b.getAttribute(sel), b); } catch (err) { errToast(err); } });
  });
  act('data-ignore', async (id) => { toast((await post(`/api/leave-sheet/rows/${id}/ignore`)).message); refresh(); });
  act('data-restore', async (id) => { toast((await post(`/api/leave-sheet/rows/${id}/restore`)).message); refresh(); });
  act('data-wb', async (id) => {
    try { toast((await post(`/api/leave-sheet/rows/${id}/writeback`)).message); } catch (err) { errToast(err); }
    refresh();
  });
  host.querySelectorAll('[data-assign]').forEach((b) => { b.onclick = () => assignRow(rows.find((r) => r.id === b.dataset.assign), async () => { await reloadLeave(); }); });
}

function assignRow(r, done) {
  openModal('Gắn nhân sự cho đơn từ Form', `<form id="asForm" novalidate>
    <p class="meta">Trên Form: <b>${esc(r.emp_name || '')}</b> · mã <b>${esc(r.emp_code || '—')}</b> · ${esc(r.emp_email || '—')}</p>
    <div class="field"><label for="as_emp">Nhân sự *</label><select id="as_emp"><option value="">Đang tải...</option></select></div>
    <label class="check-row"><input type="checkbox" id="as_remember" checked> Nhớ cho mọi đơn cùng mã / email (cả các lần đồng bộ sau)</label>
    <div class="actions"><button type="button" class="btn" id="asCancel">Huỷ</button><button class="btn primary" id="asOk">Gắn và nhập đơn</button></div></form>`);
  fillEmployees($('as_emp'), '');
  $('asCancel').onclick = closeAll;
  $('asForm').onsubmit = (e) => {
    e.preventDefault();
    if (!$('as_emp').value) return toast('Chọn nhân sự');
    submitting($('asOk'), async () => {
      try {
        const res = await post(`/api/leave-sheet/rows/${r.id}/assign`, { employee_id: $('as_emp').value, remember: $('as_remember').checked });
        closeAll(); toast(res.message); done();
      } catch (err) { errToast(err); }
    });
  };
}

function sheetConfig(sh, done) {
  const c = sh.config;
  const cut = c.cutover_at ? c.cutover_at.replace(' ', 'T').slice(0, 16) : '';
  const chk = (id, on, label, hint = '') => `<label class="check-row"><input type="checkbox" id="${id}"${on ? ' checked' : ''}> ${esc(label)}${hint ? ` <span class="meta">${esc(hint)}</span>` : ''}</label>`;
  const meOk = sh.me_google.sheets;
  openModal('Cấu hình đồng bộ Google Form', `<form id="scForm" novalidate>
    <div class="field" style="grid-column:1/-1"><label for="sc_url">URL Google Sheet (bảng câu trả lời của Form)</label>
      <input id="sc_url" value="${esc(c.url || (c.spreadsheet_id ? `https://docs.google.com/spreadsheets/d/${c.spreadsheet_id}/edit` : ''))}" placeholder="https://docs.google.com/spreadsheets/d/.../edit"></div>
    <div class="row2">
      <div class="field"><label for="sc_tab_current">Tab đang nhận đơn *</label><input id="sc_tab_current" value="${esc(c.tab_current || 'Form Responses')}"></div>
      <div class="field"><label for="sc_tab_history">Tab lịch sử (không bắt buộc)</label><input id="sc_tab_history" value="${esc(c.tab_history || '')}" placeholder="vd: Form Responses 2025"></div>
      <div class="field"><label for="sc_cutover_at">Mốc chuyển đổi</label><input id="sc_cutover_at" type="datetime-local" value="${esc(cut)}"></div>
      <div class="field"><label for="sc_balance_tab">Tab hạn mức ({year} = năm)</label><input id="sc_balance_tab" value="${esc(c.balance_tab || 'Annual Leave {year}')}"></div>
    </div>
    <p class="meta">Đơn gửi <b>trước</b> mốc = đã duyệt qua email (nhập là "Đã duyệt"); gửi <b>sau</b> mốc = chờ quản lý duyệt trong hệ thống. Để trống = lúc lưu.</p>
    ${chk('sc_enabled', c.enabled, 'Bật đồng bộ tự động', '(mỗi 5 phút)')}
    ${chk('sc_writeback', c.writeback, 'Ghi kết quả duyệt ngược lên Sheet', `(cột "${sh.status_headers.join('", "')}")`)}
    ${chk('sc_notify_managers', c.notify_managers, 'Gửi thư báo quản lý khi có đơn mới', '(Gmail của tài khoản đồng bộ)')}
    ${chk('sc_notify_employee', c.notify_employee, 'Gửi thư báo nhân viên khi có kết quả')}
    <div class="panel lv-gpanel">
      ${chk('sc_use_me', !sh.sync_user || sh.sync_user.is_me, 'Dùng tài khoản Google của tôi để đồng bộ')}
      <p class="meta">${meOk ? 'Tài khoản Google của bạn đã cấp quyền Sheets.' : 'Tài khoản của bạn chưa kết nối Google hoặc chưa cấp quyền Sheets.'}
        ${sh.sync_user && !sh.sync_user.is_me ? ` Đang dùng tài khoản của ${esc(sh.sync_user.name || sh.sync_user.email)}.` : ''}</p>
      ${meOk && (sh.me_google.gmail || !(c.notify_managers || c.notify_employee)) ? '' : '<button type="button" class="btn" id="scConnect">Kết nối Google</button>'}
    </div>
    <div class="actions"><button type="button" class="btn" id="scCancel">Huỷ</button><button class="btn primary" id="scSave">Lưu</button></div></form>`);
  $('scCancel').onclick = closeAll;
  if ($('scConnect')) $('scConnect').onclick = () => connectGoogle($('sc_notify_managers').checked || $('sc_notify_employee').checked ? ['sheets', 'gmail'] : ['sheets'], '/leave');
  $('scForm').onsubmit = (e) => {
    e.preventDefault();
    const v = (id) => $(id).value.trim() || null;
    const body = {
      url: v('sc_url'), tab_current: v('sc_tab_current'), tab_history: v('sc_tab_history'), cutover_at: v('sc_cutover_at'),
      balance_tab: v('sc_balance_tab'),
      enabled: $('sc_enabled').checked, writeback: $('sc_writeback').checked,
      notify_managers: $('sc_notify_managers').checked, notify_employee: $('sc_notify_employee').checked, use_me: $('sc_use_me').checked,
    };
    submitting($('scSave'), async () => {
      try { const r = await put('/api/leave-sheet', body); closeAll(); toast(r.message); done(); } catch (err) {
        showFieldErrors($('scForm'), err, 'sc_');
        if (!Object.keys(err.errors || {}).length) errToast(err);
      }
    });
  };
}

async function sheetTest(button) {
  await submitting(button, async () => {
    let r;
    try { r = await post('/api/leave-sheet/test'); } catch (err) {
      errToast(err);
      if (err.body?.needs_reconnect) connectGoogle(['sheets'], '/leave');
      return;
    }
    openModal('Kiểm tra kết nối Google Sheet', `<p class="meta">Các tab trong bảng tính: ${r.tabs.map((t) => `<span class="tag">${esc(t)}</span>`).join(' ')}</p>
      ${r.checked.map((t) => `<div class="panel lv-test"><h4>${esc(t.tab)}</h4>${!t.ok ? `<div class="msg err">${esc(t.message)}</div>` : `
        <p>${esc(t.rows)} dòng đơn · email quản lý ở cột <b>${esc(t.approver_column)}</b></p>
        <p class="meta">Cột trạng thái sẽ dùng: ${t.status_columns.map((x) => `${esc(x.title)} → <b>${esc(x.column)}</b>${x.exists ? '' : ' (sẽ ghi tiêu đề)'}`).join(' · ') || '—'}</p>
        ${t.missing.length ? `<div class="msg err">Không còn cột trống cho: ${t.missing.map(esc).join(', ')} — thêm cột sau cột ${esc(t.approver_column)} nếu cần ghi ngược ở tab này.</div>` : ''}`}</div>`).join('')}
      <div class="actions"><button class="btn" id="stClose">Đóng</button></div>`);
    $('stClose').onclick = closeAll;
  });
}

function balanceImport(c) {
  const y = new Date().getFullYear();
  const tabFor = (yy) => (c.balance_tab || 'Annual Leave {year}').replace('{year}', yy);
  openModal('Nhập hạn mức phép từ Google Sheet', `<div class="lv-bal-bar">
      <div class="field"><label for="biYear">Năm</label><select id="biYear">${[y - 1, y, y + 1].map((x) => `<option value="${x}"${x === y ? ' selected' : ''}>${x}</option>`).join('')}</select></div>
      <div class="field"><label for="biTab">Tab</label><input id="biTab" value="${esc(tabFor(y))}"></div>
      <div class="field"><label>&nbsp;</label><button class="btn" id="biLoad">Xem đối chiếu</button></div>
    </div>
    <p class="meta">Đọc cột TOTAL.&lt;năm&gt; (hạn mức), TAKEN / BALANCE (đã nghỉ / còn lại trên Sheet) và so với số hệ thống tính từ các đơn đã duyệt.
      "Nhập" ghi TOTAL vào Hạn mức phép năm của từng nhân sự khớp mã.</p>
    <div id="biBody"></div>`);
  $('biYear').onchange = () => { $('biTab').value = tabFor($('biYear').value); };
  const run = (apply, button) => submitting(button, async () => {
    let r;
    try { r = await post('/api/leave-sheet/balances', { year: Number($('biYear').value), tab: $('biTab').value.trim() || null, apply }); } catch (err) { errToast(err); return; }
    toast(r.message, 5000);
    if (apply) return closeAll();
    $('biBody').innerHTML = `<p><b>${esc(r.matched)}</b> nhân sự khớp mã · <b>${esc(r.unmatched)}</b> không khớp · <b>${esc(r.diff)}</b> chênh lệch số đã nghỉ</p>
      <div class="tbl-wrap"><table class="grid lv-bal"><thead><tr><th>Mã</th><th>Nhân sự</th><th>Hạn mức (Sheet)</th><th>Đã nghỉ (Sheet)</th><th>Còn lại (Sheet)</th><th>Đã nghỉ (hệ thống)</th><th>Chênh lệch</th></tr></thead>
      <tbody>${r.rows.map((x) => `<tr><td>${esc(x.employee_code)}</td>
        <td>${x.employee_id ? esc(x.full_name) : `<span class="tag warn">Không khớp</span> ${esc(x.sheet_name || '')}`}</td>
        <td>${esc(num(x.total))}</td><td>${esc(num(x.sheet_taken))}</td><td>${esc(num(x.sheet_balance))}</td><td>${esc(num(x.system_used))}</td>
        <td class="${x.taken_diff ? 'lv-neg' : ''}">${x.taken_diff == null ? '' : esc((x.taken_diff > 0 ? '+' : '') + num(x.taken_diff))}</td></tr>`).join('')}</tbody></table></div>
      <div class="actions"><button class="btn" id="biCancel">Đóng</button><button class="btn primary" id="biApply"${r.matched ? '' : ' disabled'}>Nhập hạn mức cho ${esc(r.matched)} nhân sự</button></div>`;
    $('biCancel').onclick = closeAll;
    $('biApply').onclick = () => run(true, $('biApply'));
  });
  $('biLoad').onclick = () => run(false, $('biLoad'));
}

/* ---------- Tổng hợp phép năm: nguyên bảng tab "Annual Leave <năm>" của Google Sheet ---------- */

const ls = { year: null, kind: 'annual', q: '', dept: '' };
const lsCol = (cols, re) => cols.findIndex((c) => re.test(String(c).trim().toLowerCase()));

async function renderAnnualPanel(host, nowYear) {
  ls.year ??= nowYear;
  const { year, kind } = ls;
  host.innerHTML = '<p class="empty">Đang tải...</p>';
  let r;
  try { r = await get('/api/leave-summary' + qs({ year, kind })); } catch (err) {
    if (host.isConnected && year === ls.year && kind === ls.kind) host.innerHTML = `<div class="msg err">${esc(err.message)}</div>`;
    return;
  }
  if (!host.isConnected || year !== ls.year || kind !== ls.kind) return; // đã chuyển tab / đổi năm, loại khi đang tải
  drawAnnual(host, r, nowYear);
}

function drawAnnual(host, r, nowYear) {
  const cols = r.columns || [];
  const nameCol = lsCol(cols, /^employee name/);
  const deptCol = lsCol(cols, /^(dept|department|bộ phận|phòng ban)$/);
  const depts = deptCol < 0 ? [] : [...new Set(r.rows.map((x) => x.cells[deptCol]).filter(Boolean))].sort();
  if (ls.dept && !depts.includes(ls.dept)) ls.dept = '';
  const at = r.fetched_at ? dmyhm(new Date(r.fetched_at).toLocaleString('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh' }).replace(' ', 'T')) : '';

  host.innerHTML = `<div class="ls-bar">
      <label class="lv-f"><span>Bảng</span><select id="lsKind">${[['annual', 'Phép năm'], ['unpaid', 'Không lương']].map(([k, t]) => `<option value="${k}"${k === ls.kind ? ' selected' : ''}>${t}</option>`).join('')}</select></label>
      <label class="lv-f"><span>Năm</span><select id="lsYear">${[nowYear, nowYear - 1].map((y) => `<option value="${y}"${y === ls.year ? ' selected' : ''}>${y}</option>`).join('')}</select></label>
      <label class="lv-f ls-q"><span>Tìm</span><input type="search" id="lsQ" placeholder="Mã hoặc tên nhân sự" value="${esc(ls.q)}"></label>
      ${deptCol >= 0 ? `<label class="lv-f"><span>Dept</span><select id="lsDept"><option value="">Tất cả</option>
        ${depts.map((x) => `<option value="${esc(x)}"${x === ls.dept ? ' selected' : ''}>${esc(x)}</option>`).join('')}</select></label>` : ''}
      <span class="spacer"></span>
      <div class="ls-side">
        ${at ? `<span class="meta">Cập nhật lúc ${esc(at)}</span>` : ''}
        ${r.can_refresh ? '<button class="btn sm" id="lsRefresh">Tải lại từ Sheet</button>' : ''}
        ${cols.length ? '<button class="btn sm" id="lsExport">Xuất Excel</button>' : ''}
      </div>
    </div>
    ${r.error && r.can_refresh ? `<div class="msg err">${esc(r.error)}</div>` : ''}
    <div id="lsTbl"></div>`;

  const drawTable = () => {
    const box = $('lsTbl');
    if (!cols.length) { box.innerHTML = r.error && r.can_refresh ? '' : '<div class="empty">Chưa có dữ liệu.</div>'; return; }
    const s = ls.q.toLowerCase().trim();
    const rows = r.rows.filter((x) => (!s || `${x.cells[0] || ''} ${nameCol >= 0 ? x.cells[nameCol] || '' : ''}`.toLowerCase().includes(s))
      && (!ls.dept || x.cells[deptCol] === ls.dept));
    if (!rows.length) { box.innerHTML = `<div class="empty">${r.rows.length ? 'Không có dòng phù hợp.' : 'Không có dòng nào trong phạm vi của bạn.'}</div>`; return; }
    const cls = (i) => (r.numeric?.[i] ? ' class="ls-num"' : '');
    box.innerHTML = `<div class="tbl-wrap ls-wrap"><table class="grid ls-table"><thead><tr>${cols.map((c, i) => `<th${cls(i)}>${esc(c)}</th>`).join('')}</tr></thead>
      <tbody>${rows.map((x) => `<tr>${cols.map((_, i) => {
        const v = x.cells[i] ?? '';
        return i === nameCol && x.employee_id && v
          ? `<td><a href="/people?id=${encodeURIComponent(x.employee_id)}" data-link>${esc(v)}</a></td>`
          : `<td${cls(i)}>${esc(v)}</td>`;
      }).join('')}</tr>`).join('')}</tbody></table></div>`;
  };
  drawTable();

  $('lsYear').onchange = (e) => { ls.year = Number(e.target.value); renderAnnualPanel(host, nowYear); };
  $('lsKind').onchange = (e) => { ls.kind = e.target.value; renderAnnualPanel(host, nowYear); };
  $('lsQ').oninput = (e) => { ls.q = e.target.value; drawTable(); };
  if ($('lsDept')) $('lsDept').onchange = (e) => { ls.dept = e.target.value; drawTable(); };
  if ($('lsRefresh')) {
    $('lsRefresh').onclick = () => submitting($('lsRefresh'), async () => {
      try {
        const res = await post('/api/leave-summary/refresh', { year: ls.year, kind: ls.kind });
        toast(res.message);
        if (host.isConnected) drawAnnual(host, res, nowYear);
      } catch (err) {
        errToast(err);
        if (err.body?.needs_reconnect && await confirmBox('Kết nối Google', 'Tài khoản đồng bộ cần kết nối lại Google (quyền Sheets). Mở trang kết nối?', { ok: 'Kết nối' })) connectGoogle(['sheets'], '/leave');
      }
    });
  }
  if ($('lsExport')) {
    $('lsExport').onclick = () => submitting($('lsExport'), async () => {
      try {
        const [XLSX, data] = await Promise.all([import('../vendor/xlsx-0.20.3.mjs'), get('/api/leave-summary/export' + qs({ year: ls.year, kind: ls.kind }))]);
        const ws = XLSX.utils.aoa_to_sheet([data.headers, ...data.rows]);
        ws['!cols'] = data.headers.map((h) => ({ wch: Math.min(38, Math.max(10, String(h).length + 4)) }));
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, data.sheet);
        XLSX.writeFile(wb, data.filename);
        toast(`Đã xuất ${data.rows.length} dòng`);
      } catch (err) { errToast(err); }
    });
  }
}
