/*
 * Lịch hẹn: phỏng vấn / họp / onboarding… → Google Calendar của người tổ chức → thư mời (Gmail của người dùng,
 * máy chủ thư, hoặc Gmail soạn sẵn). Giờ luôn là giờ VN: máy chủ trả ISO dạng "2026-10-22T09:00:00+07:00",
 * nên ngày = 10 ký tự đầu, giờ = ký tự 11–16 (không phụ thuộc múi giờ của máy người dùng).
 *
 * Dùng từ màn hình khác: openAppointmentForm({ candidate, kind, onDone }), openAppointment(id, { back }),
 * renderCandidateAppointments(host, candidate, { back }).
 */
import { get, patch, post, qs } from '../core/api.js';
import { addDays, today } from '../core/dates.js';
import { $, closeAll, esc, fmtDateTime, openDrawer, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { downloadFile } from '../core/fileviewer.js';
import { connectGoogle, consumeGoogleReturn, googleStatus, hasGoogle } from '../core/google.js';
import { perm, session } from '../core/session.js';

export const READY = true;

export const KINDS = { interview: 'Phỏng vấn', meeting: 'Họp', onboarding: 'Onboarding', probation: 'Đánh giá thử việc', other: 'Khác' };
const STATUS = { scheduled: 'Đã đặt', done: 'Đã diễn ra', cancelled: 'Đã huỷ', no_show: 'Không đến' };
const ROLE = { candidate: 'Ứng viên', interviewer: 'Người phỏng vấn', guest: 'Khách' };
const RESPONSE = { accepted: ['Đồng ý', 'ok'], declined: ['Từ chối', 'warn'], tentative: ['Có thể', 'soon'], needsAction: ['Chưa trả lời', ''] };
const WEEKDAY = ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'];
const DURATIONS = [30, 45, 60, 90];
const H0 = 7;
const H1 = 19;
const SPAN = (H1 - H0) * 60;
const EMAIL_RE = /^[^@\s]+@[^@\s.]+\.[^@\s]+$/;

/* ---------- giờ & ngày (chuỗi giờ VN) ---------- */
const dOf = (iso) => String(iso).slice(0, 10);
const hmOf = (iso) => String(iso).slice(11, 16);
const toMin = (hm) => { const [h, m] = String(hm).split(':').map(Number); return h * 60 + (m || 0); };
const fromMin = (n) => `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;
const dmy = (ymd) => `${ymd.slice(8, 10)}/${ymd.slice(5, 7)}/${ymd.slice(0, 4)}`;
const dm = (ymd) => `${ymd.slice(8, 10)}/${ymd.slice(5, 7)}`;
const wd = (ymd) => WEEKDAY[new Date(ymd + 'T00:00:00').getDay()];
const mondayOf = (ymd) => { const n = new Date(ymd + 'T00:00:00').getDay(); return addDays(ymd, n === 0 ? -6 : 1 - n); };
const nowHM = () => { const d = new Date(); return fromMin(d.getHours() * 60 + d.getMinutes()); };
const pct = (min) => Math.max(0, Math.min(100, ((min - H0 * 60) / SPAN) * 100));

const canInterview = () => perm('candidates', 'edit');
const canOther = () => perm('mail', 'create');
const canCreate = () => canInterview() || canOther();
const firstError = (err) => Object.values(err?.errors || {})[0]?.[0] || err?.message || 'Lỗi';

function syncTag(a) {
  if (a.status === 'cancelled') return '';
  if (a.calendar_synced && a.google_event) return '<span class="tag ok">Đã đồng bộ Google</span>';
  if (a.sync_error) return '<span class="tag warn">Chưa đồng bộ Google</span>';
  return '<span class="tag">Chỉ trong hệ thống</span>';
}
const statusTag = (a) => `<span class="tag ${a.status === 'scheduled' ? '' : a.status === 'done' ? 'ok' : 'warn'}">${esc(STATUS[a.status] || a.status)}</span>`;
const kindTag = (a) => `<span class="tag sch-k-${esc(a.kind)}">${esc(KINDS[a.kind] || a.kind)}</span>`;

/* =================== MÀN HÌNH LỊCH HẸN =================== */
const st = { week: mondayOf(today()), mine: false, kind: '', showCancelled: false, rows: [], upcoming: [], g: null, view: null };

export async function renderSchedule(view, toolbar) {
  consumeGoogleReturn();
  st.view = view;
  toolbar.innerHTML = `
    <button class="btn sm" id="schPrev" aria-label="Tuần trước">‹</button>
    <button class="btn sm" id="schToday">Tuần này</button>
    <button class="btn sm" id="schNext" aria-label="Tuần sau">›</button>
    <b id="schRange" class="sch-range"></b>
    <select id="schMine" aria-label="Phạm vi"><option value="0">Tất cả</option><option value="1">Của tôi</option></select>
    <select id="schKind" aria-label="Loại lịch"><option value="">Mọi loại</option>
      ${Object.entries(KINDS).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select>
    <label class="check"><input type="checkbox" id="schCancelled"> Hiện lịch đã huỷ</label>
    <span class="spacer"></span>
    ${canCreate() ? '<button class="btn primary" id="schAdd">+ Đặt lịch</button>' : ''}`;
  $('schMine').value = st.mine ? '1' : '0';
  $('schKind').value = st.kind;
  $('schCancelled').checked = st.showCancelled;
  $('schPrev').onclick = () => { st.week = addDays(st.week, -7); load(); };
  $('schNext').onclick = () => { st.week = addDays(st.week, 7); load(); };
  $('schToday').onclick = () => { st.week = mondayOf(today()); load(); };
  $('schMine').onchange = (e) => { st.mine = e.target.value === '1'; load(); };
  $('schKind').onchange = (e) => { st.kind = e.target.value; load(); };
  $('schCancelled').onchange = (e) => { st.showCancelled = e.target.checked; draw(); };
  if ($('schAdd')) $('schAdd').onclick = () => openAppointmentForm({ onDone: load });

  view.innerHTML = '<div id="schBanner"></div><div id="schMain"><p class="empty">Đang tải...</p></div>';
  googleStatus({ fresh: true }).then((g) => { st.g = g; banner(); }).catch(() => { st.g = null; });
  await load();
}

function banner() {
  const host = $('schBanner');
  const g = st.g;
  if (!host || !g) return;
  if (!g.configured) {
    host.innerHTML = `<div class="panel sch-banner"><p class="meta">Hệ thống chưa cấu hình kết nối Google: lịch hẹn chỉ lưu trong hệ thống.
      Sau khi đặt lịch, dùng nút "Thêm vào Google Calendar" hoặc tải file .ics để đưa vào lịch của bạn.</p></div>`;
    return;
  }
  if (!hasGoogle(g, 'calendar')) {
    host.innerHTML = `<div class="panel sch-banner"><div class="sch-banner-row"><div>
        <b>Kết nối Google để lịch hẹn tự lên Google Calendar</b>
        <p class="meta">Tạo sự kiện trên lịch của bạn kèm link Google Meet, Google tự gửi lời mời cho khách; xem giờ bận của người được mời
        và gửi thư mời từ Gmail của bạn. Chưa kết nối vẫn đặt lịch được (lưu trong hệ thống + file .ics).</p></div>
        <button class="btn primary" id="schConnect">Kết nối Google</button></div></div>`;
    $('schConnect').onclick = () => connectGoogle(['calendar', 'freebusy', 'gmail'], '/schedule');
    return;
  }
  const missing = [['freebusy', 'xem giờ bận'], ['gmail', 'gửi thư từ Gmail']].filter(([k]) => !hasGoogle(g, k));
  host.innerHTML = missing.length
    ? `<div class="panel sch-banner"><div class="sch-banner-row"><p class="meta">Đã kết nối Google <b>${esc(g.google_email)}</b>.
        Chưa cấp quyền: ${esc(missing.map((m) => m[1]).join(', '))}.</p>
        <button class="btn" id="schMore">Cấp thêm quyền</button></div></div>`
    : '';
  if ($('schMore')) $('schMore').onclick = () => connectGoogle(['calendar', 'freebusy', 'gmail'], '/schedule');
}

async function load() {
  if (!$('schMain') || !$('schRange')) return;
  const week = st.week;
  $('schRange').textContent = `${dm(week)} – ${dmy(addDays(week, 6))}`;
  const common = { mine: st.mine ? 1 : '', kind: st.kind };
  try {
    const [rows, up] = await Promise.all([
      get('/api/appointments' + qs({ ...common, from: `${week}T00:00`, to: `${addDays(week, 7)}T00:00` })),
      get('/api/appointments' + qs({ ...common, upcoming: 1, limit: 30 })),
    ]);
    if (week !== st.week || !$('schMain')) return; // đã đổi tuần / rời màn hình trong lúc chờ
    st.rows = rows.data;
    st.upcoming = up.data;
    draw();
  } catch (err) {
    if ($('schMain')) $('schMain').innerHTML = `<div class="msg err">${esc(err.message)}</div>`;
  }
}

function draw() {
  const host = $('schMain');
  if (!host) return;
  const rows = st.rows.filter((a) => st.showCancelled || a.status !== 'cancelled');
  const days = [...Array(7)].map((_, i) => addDays(st.week, i));
  const t = today();
  const byDay = Object.fromEntries(days.map((d) => [d, rows.filter((a) => dOf(a.starts_at) === d)]));

  const hours = [...Array(H1 - H0)].map((_, i) => `<div class="sch-h">${String(H0 + i).padStart(2, '0')}:00</div>`).join('');
  const grid = `<div class="sch-week" role="grid" aria-label="Lịch tuần">
      <div class="sch-head"><div></div>${days.map((d) => `<div class="${d === t ? 'today' : ''}">${wd(d)} <b>${dm(d)}</b></div>`).join('')}</div>
      <div class="sch-body"><div class="sch-hours">${hours}</div>
        ${days.map((d) => `<div class="sch-day${d === t ? ' today' : ''}" data-date="${d}">${blocks(byDay[d])}${d === t ? nowLine() : ''}</div>`).join('')}
      </div></div>`;
  // Điện thoại: danh sách theo ngày thay cho lịch tuần.
  const mlist = `<div class="sch-mlist">${days.map((d) => byDay[d].length ? `<h4 class="sch-dayh${d === t ? ' today' : ''}">${wd(d)} ${dmy(d)}</h4>
      ${byDay[d].map((a) => itemHTML(a)).join('')}` : '').join('') || '<p class="empty">Tuần này chưa có lịch hẹn.</p>'}</div>`;
  const up = st.upcoming.length ? st.upcoming.map((a) => itemHTML(a, true)).join('') : '<p class="empty">Không có lịch hẹn sắp tới.</p>';

  host.innerHTML = `<div class="sch-layout"><div class="sch-cal">${grid}${mlist}</div>
    <aside class="panel sch-side"><h4>Sắp tới</h4>${up}</aside></div>`;

  host.querySelectorAll('[data-appt]').forEach((el) => {
    el.addEventListener('click', (e) => { e.stopPropagation(); openAppointment(el.dataset.appt, { onChange: load }); });
    el.addEventListener('keydown', (e) => { if (e.key === 'Enter') openAppointment(el.dataset.appt, { onChange: load }); });
  });
  if (canCreate()) {
    host.querySelectorAll('.sch-day').forEach((col) => col.addEventListener('click', (e) => {
      if (e.target.closest('[data-appt]')) return;
      const r = col.getBoundingClientRect();
      const min = H0 * 60 + Math.floor((((e.clientY - r.top) / r.height) * SPAN) / 30) * 30;
      openAppointmentForm({ date: col.dataset.date, time: fromMin(Math.min(min, H1 * 60 - 30)), onDone: load });
    }));
  }
}

function nowLine() {
  const m = toMin(nowHM());
  return m >= H0 * 60 && m <= H1 * 60 ? `<i class="sch-now" style="top:${pct(m)}%"></i>` : '';
}

/** Khối lịch trong một ngày; lịch chồng giờ chia làn cạnh nhau. */
function blocks(list) {
  const items = list.map((a) => ({ a, s: toMin(hmOf(a.starts_at)), e: dOf(a.ends_at) === dOf(a.starts_at) ? toMin(hmOf(a.ends_at)) : 24 * 60 }))
    .sort((x, y) => x.s - y.s || y.e - x.e);
  const lanesEnd = [];
  let cluster = [];
  let clusterEnd = -1;
  const out = [];
  const flush = () => { const n = Math.max(1, ...cluster.map((c) => c.lane + 1)); cluster.forEach((c) => { c.lanes = n; }); out.push(...cluster); cluster = []; lanesEnd.length = 0; };
  for (const it of items) {
    if (it.s >= clusterEnd && cluster.length) flush();
    let lane = lanesEnd.findIndex((end) => end <= it.s);
    if (lane < 0) { lane = lanesEnd.length; lanesEnd.push(it.e); } else lanesEnd[lane] = it.e;
    it.lane = lane;
    cluster.push(it);
    clusterEnd = Math.max(clusterEnd, it.e);
  }
  if (cluster.length) flush();
  return out.map(({ a, s, e, lane, lanes }) => {
    const top = pct(s);
    const h = Math.max(pct(e) - top, 3.2);
    const w = 100 / lanes;
    const tip = `${hmOf(a.starts_at)}–${hmOf(a.ends_at)} · ${a.title}`;
    return `<div class="sch-ev sch-k-${esc(a.kind)}${a.status !== 'scheduled' ? ' st-' + esc(a.status) : ''}" data-appt="${esc(a.id)}" tabindex="0"
      style="top:${top}%;height:${h}%;left:calc(${lane * w}% + 2px);width:calc(${w}% - 4px)" title="${esc(tip)}">
      <b>${esc(hmOf(a.starts_at))}</b> ${esc(a.title)}${a.calendar_synced && a.google_event ? '' : a.sync_error ? ' <span class="sch-dot warn" title="Chưa đồng bộ Google">!</span>' : ''}</div>`;
  }).join('');
}

function itemHTML(a, withDate = false) {
  return `<div class="sch-item sch-k-${esc(a.kind)}${a.status === 'cancelled' ? ' st-cancelled' : ''}" data-appt="${esc(a.id)}" tabindex="0">
    <div class="sch-item-when">${withDate ? `${wd(dOf(a.starts_at))} ${esc(dm(dOf(a.starts_at)))} · ` : ''}${esc(hmOf(a.starts_at))}–${esc(hmOf(a.ends_at))}</div>
    <div class="sch-item-title">${esc(a.title)}</div>
    <div class="tags">${kindTag(a)}${a.status !== 'scheduled' ? statusTag(a) : ''}${a.online ? '<span class="tag">Meet</span>' : ''}${a.sync_error && a.status === 'scheduled' ? '<span class="tag warn">Chưa đồng bộ</span>' : ''}</div></div>`;
}

/* =================== CHI TIẾT (drawer) =================== */
export async function openAppointment(id, { back = null, onChange = null } = {}) {
  openDrawer('Lịch hẹn', '<p class="empty">Đang tải...</p>');
  let r;
  try { r = await get(`/api/appointments/${id}?refresh=1`); } catch (err) { toast(err.message, 6000); return closeAll(); }
  const a = r.data;
  const changed = () => { onChange?.(); };
  const reopen = () => openAppointment(id, { back, onChange });
  $('dName').textContent = a.title;
  const started = new Date(a.starts_at) <= new Date();
  const att = (a.attendees || []).map((x) => {
    const rs = RESPONSE[x.response_status];
    return `<li><span>${esc(x.name || x.email)}${x.name ? ` <span class="meta">${esc(x.email)}</span>` : ''}</span>
      <span class="tags"><span class="tag">${esc(ROLE[x.role] || 'Khách')}</span>${rs ? `<span class="tag ${rs[1]}">${esc(rs[0])}</span>` : ''}</span></li>`;
  }).join('') || '<li class="meta">Chưa có khách mời</li>';

  $('dBody').innerHTML = `
    ${back ? '<button type="button" class="btn ghost sch-back" id="aBack">‹ Quay lại</button>' : ''}
    <div class="tags" style="margin-bottom:10px">${kindTag(a)}${statusTag(a)}${syncTag(a)}</div>
    <p class="sch-when"><b>${esc(a.when)}</b></p>
    ${a.location ? `<p>Địa điểm: ${esc(a.location)}</p>` : ''}
    ${a.meet_url ? `<p>Google Meet: <a href="${esc(a.meet_url)}" target="_blank" rel="noopener">${esc(a.meet_url)}</a></p>` : a.online ? '<p class="meta">Họp trực tuyến — link Meet có khi lịch được đồng bộ lên Google.</p>' : ''}
    ${a.candidate ? `<p>Ứng viên: <b>${esc(a.candidate.full_name)}</b>${a.job ? ` · ${esc(a.job.title)}` : ''}</p>` : ''}
    ${a.employee ? `<p>Nhân sự: <b>${esc(a.employee.full_name)}</b></p>` : ''}
    <p class="meta">Người tổ chức: ${esc(a.organizer?.name || '—')}${a.organizer?.email ? ` (${esc(a.organizer.email)})` : ''}</p>
    ${r.notice ? `<div class="msg err">${esc(r.notice)}</div>` : ''}
    ${a.sync_error && a.status === 'scheduled' ? `<div class="panel sch-warn"><p class="meta">${esc(a.sync_error)}</p>
      ${a.can_sync ? '<button type="button" class="btn sm" id="aSync">Thử đồng bộ lại</button>' : ''}</div>` : ''}
    <h4 class="sch-h4">Khách mời${a.attendees_refreshed_at ? ` <span class="meta">· phản hồi cập nhật ${esc(fmtDateTime(a.attendees_refreshed_at))}</span>` : ''}</h4>
    <ul class="sch-att">${att}</ul>
    ${a.description ? `<h4 class="sch-h4">Nội dung</h4><div class="sch-pre">${esc(a.description)}</div>` : ''}
    ${a.cancel_reason ? `<p class="meta">Lý do huỷ: ${esc(a.cancel_reason)}</p>` : ''}
    ${a.result_note ? `<h4 class="sch-h4">Ghi chú kết quả</h4><div class="sch-pre">${esc(a.result_note)}</div>` : ''}
    <div class="actions sch-actions">
      ${a.google_html_link ? `<a class="btn" href="${esc(a.google_html_link)}" target="_blank" rel="noopener">Mở Google Calendar</a>` : ''}
      ${!a.google_event && a.status === 'scheduled' ? `<a class="btn" href="${esc(a.gcal_template_url)}" target="_blank" rel="noopener">Thêm vào Google Calendar</a>` : ''}
      <button type="button" class="btn" id="aIcs">Tải .ics</button>
      ${a.can_manage ? '<button type="button" class="btn" id="aMail">Gửi thư</button>' : ''}
    </div>
    ${a.can_manage && a.status === 'scheduled' ? `<div class="actions sch-actions">
      <button type="button" class="btn danger" id="aCancel">Huỷ lịch</button>
      ${started ? '<button type="button" class="btn" id="aDone">Ghi kết quả</button>' : ''}
      <button type="button" class="btn primary" id="aEdit">Đổi giờ / sửa</button></div>` : ''}`;

  if ($('aBack')) $('aBack').onclick = back;
  $('aIcs').onclick = () => downloadFile(`/api/appointments/${id}/ics`, 'lich-hen.ics').catch((err) => toast(err.message, 6000));
  if ($('aMail')) $('aMail').onclick = () => composeAppointmentMail(a, { purpose: a.status === 'cancelled' ? 'cancel' : 'invite', onDone: reopen });
  if ($('aSync')) {
    $('aSync').onclick = () => submitting($('aSync'), async () => {
      try {
        const res = await post(`/api/appointments/${id}/sync`);
        toast(res.warning || 'Đã đồng bộ Google Calendar', res.warning ? 8000 : 3000);
        changed();
        reopen();
      } catch (err) {
        toast(err.message, 7000);
      }
    });
  }
  if ($('aEdit')) $('aEdit').onclick = () => openAppointmentForm({ appt: a, onDone: () => { changed(); reopen(); } });
  if ($('aCancel')) $('aCancel').onclick = () => cancelForm(a, { onDone: () => { changed(); reopen(); } });
  if ($('aDone')) $('aDone').onclick = () => completeForm(a, { onDone: () => { changed(); reopen(); } });
}

function cancelForm(a, { onDone }) {
  const hasGuests = (a.attendees || []).length > 0;
  openModal('Huỷ lịch hẹn', `
    <p><b>${esc(a.title)}</b><br><span class="meta">${esc(a.when)}</span></p>
    <div class="field"><label for="cReason">Lý do (không bắt buộc)</label><textarea id="cReason" rows="3" placeholder="vd: ứng viên xin dời lịch"></textarea></div>
    ${a.google_event && a.is_organizer ? `<label class="check-row"><input type="checkbox" id="cNotify" ${a.send_updates ? 'checked' : ''}> Google báo huỷ cho khách</label>` : ''}
    ${a.google_event && !a.is_organizer ? '<p class="meta">Lịch nằm trên Google Calendar của người tổ chức — hệ thống sẽ đánh dấu huỷ, người tổ chức cần đồng bộ lại để xoá trên Google.</p>' : ''}
    ${hasGuests ? '<label class="check-row"><input type="checkbox" id="cMail" checked> Soạn thư báo huỷ sau khi huỷ</label>' : ''}
    <div class="actions"><button type="button" class="btn" id="cNo">Không huỷ</button><button type="button" class="btn danger" id="cYes">Huỷ lịch</button></div>`);
  $('cNo').onclick = () => { closeAll(); onDone?.(); };
  $('cYes').onclick = () => submitting($('cYes'), async () => {
    const body = { reason: $('cReason').value.trim() || null };
    if ($('cNotify')) body.send_updates = $('cNotify').checked;
    const mail = $('cMail')?.checked;
    try {
      const res = await post(`/api/appointments/${a.id}/cancel`, body);
      toast(res.warning || 'Đã huỷ lịch hẹn', res.warning ? 9000 : 3000);
      if (mail) return composeAppointmentMail(res.data, { purpose: 'cancel', onDone });
      closeAll();
      onDone?.();
    } catch (err) { toast(firstError(err), 7000); }
  });
}

function completeForm(a, { onDone }) {
  openModal('Ghi kết quả', `
    <p><b>${esc(a.title)}</b><br><span class="meta">${esc(a.when)}</span></p>
    <div class="sch-radios" role="radiogroup" aria-label="Kết quả">
      <label class="check-row"><input type="radio" name="cRes" value="done" checked> Đã diễn ra</label>
      <label class="check-row"><input type="radio" name="cRes" value="no_show"> ${a.kind === 'interview' ? 'Ứng viên không đến' : 'Không diễn ra / không đến'}</label></div>
    <div class="field"><label for="cNote">Ghi chú kết quả</label><textarea id="cNote" rows="5" placeholder="Nhận xét, bước tiếp theo..."></textarea></div>
    <div class="actions"><button type="button" class="btn" id="cNo">Đóng</button><button type="button" class="btn primary" id="cSave">Lưu kết quả</button></div>`);
  $('cNo').onclick = () => { closeAll(); onDone?.(); };
  $('cSave').onclick = () => submitting($('cSave'), async () => {
    try {
      await post(`/api/appointments/${a.id}/complete`, { status: document.querySelector('input[name=cRes]:checked').value, result_note: $('cNote').value.trim() || null });
      toast('Đã ghi kết quả');
      closeAll();
      onDone?.();
    } catch (err) { toast(firstError(err), 7000); }
  });
}

/* =================== ĐẶT LỊCH / ĐỔI GIỜ (modal) =================== */
let peopleCache = null;
async function people() {
  if (peopleCache) return peopleCache;
  const [emps, cands] = await Promise.all([
    get('/api/employee-options').then((r) => r.data.filter((e) => e.email && e.status !== 'left')).catch(() => []),
    perm('candidates', 'view') ? get('/api/candidates').then((r) => r.data).catch(() => []) : Promise.resolve([]),
  ]);
  peopleCache = { emps, cands };
  setTimeout(() => { peopleCache = null; }, 60000);
  return peopleCache;
}

function defaultSlot() {
  const now = toMin(nowHM());
  const next = Math.ceil((now + 15) / 30) * 30;
  if (next >= H0 * 60 + 60 && next <= 17 * 60) return { date: today(), time: fromMin(Math.max(next, 8 * 60)) };
  return { date: addDays(today(), now > 12 * 60 ? 1 : 0), time: '09:00' };
}

/**
 * Form đặt lịch / sửa lịch. candidate: ứng viên chọn sẵn (từ drawer Tuyển dụng). onDone: gọi sau khi xong (để vẽ lại).
 */
export async function openAppointmentForm({ appt = null, candidate = null, kind = null, date = null, time = null, onDone = null } = {}) {
  const kinds = Object.keys(KINDS).filter((k) => (k === 'interview' ? canInterview() : canOther()));
  if (!kinds.length) return toast('Vai trò của bạn không đặt được lịch hẹn.', 5000);
  let g = null;
  try { g = await googleStatus(); } catch { /* không có Google vẫn đặt lịch được */ }
  const { emps, cands } = await people();
  const gcal = hasGoogle(g, 'calendar');

  const slot = defaultSlot();
  const v = appt ? {
    kind: appt.kind, title: appt.title, candidate_id: appt.candidate?.id || '', date: dOf(appt.starts_at),
    start: hmOf(appt.starts_at), end: hmOf(appt.ends_at), location: appt.location || '', online: appt.online,
    description: appt.description || '', send_updates: appt.send_updates,
  } : {
    kind: kind || (candidate ? 'interview' : kinds[0]), title: '', candidate_id: candidate?.id || '', date: date || slot.date,
    start: time || slot.time, end: fromMin(toMin(time || slot.time) + 60), location: '', online: false, description: '', send_updates: true,
  };
  if (!kinds.includes(v.kind)) v.kind = kinds[0];
  // Ứng viên của lịch phỏng vấn do máy chủ tự thêm làm khách — form chỉ giữ người phỏng vấn / khách khác.
  const att = (appt?.attendees || []).filter((x) => x.role !== 'candidate').map((x) => ({ email: x.email, name: x.name || '', role: x.role || 'guest' }));
  const candList = cands.filter((c) => c.status === 'active' || c.id === v.candidate_id);
  if (candidate && !candList.some((c) => c.id === candidate.id)) candList.unshift(candidate);

  openModal(appt ? 'Đổi giờ / sửa lịch hẹn' : 'Đặt lịch hẹn', `<form id="fAppt" novalidate>
    <div class="row2">
      <div class="field"><label for="a_kind">Loại lịch</label><select id="a_kind" ${appt ? 'disabled' : ''}>${kinds.map((k) => `<option value="${k}" ${k === v.kind ? 'selected' : ''}>${esc(KINDS[k])}</option>`).join('')}</select></div>
      <div class="field" id="aCandF"><label for="a_candidate_id">Ứng viên *</label><select id="a_candidate_id" ${candidate || appt?.candidate ? 'disabled' : ''}>
        <option value="">— chọn ứng viên —</option>${candList.map((c) => `<option value="${esc(c.id)}" ${c.id === v.candidate_id ? 'selected' : ''}>${esc(c.full_name)}${c.email ? ' · ' + esc(c.email) : ' · (chưa có email)'}</option>`).join('')}
        ${appt?.candidate && !candList.some((c) => c.id === appt.candidate.id) ? `<option value="${esc(appt.candidate.id)}" selected>${esc(appt.candidate.full_name)}</option>` : ''}</select></div>
    </div>
    <div class="field"><label for="a_title">Tiêu đề</label><input id="a_title" value="${esc(v.title)}" maxlength="255"></div>
    <div class="row3">
      <div class="field"><label for="a_starts_at">Ngày *</label><input id="a_starts_at" type="date" value="${esc(v.date)}"></div>
      <div class="field"><label for="a_start">Bắt đầu *</label><input id="a_start" type="time" step="300" value="${esc(v.start)}"></div>
      <div class="field"><label for="a_ends_at">Kết thúc *</label><input id="a_ends_at" type="time" step="300" value="${esc(v.end)}"></div>
    </div>
    <div class="sch-durs" role="group" aria-label="Thời lượng">Thời lượng: ${DURATIONS.map((d) => `<button type="button" class="btn sm" data-dur="${d}">${d} phút</button>`).join('')}</div>
    <div class="row2">
      <div class="field"><label for="a_location">Địa điểm</label><input id="a_location" value="${esc(v.location)}" placeholder="vd: Phòng họp tầng 3" maxlength="500"></div>
      <div class="sch-online"><label class="check-row"><input type="checkbox" id="a_online" ${v.online ? 'checked' : ''}> Họp trực tuyến (Google Meet)</label></div>
    </div>
    <p class="meta hide" id="aMeetHint">Link Meet chỉ tự tạo khi bạn đã kết nối Google Calendar.</p>
    <div class="field"><label id="aAttLabel">Người phỏng vấn / khách mời</label>
      <div id="aAttList" class="sch-chips"></div>
      <div class="sch-addatt">
        ${emps.length ? `<select id="aEmp" aria-label="Chọn nhân sự"><option value="">+ Chọn nhân sự</option>${emps.map((e) => `<option value="${esc(e.email)}" data-name="${esc(e.full_name)}">${esc(e.full_name)}${e.title ? ' · ' + esc(e.title) : ''}</option>`).join('')}</select>` : ''}
        <input id="aEmail" type="email" placeholder="hoặc nhập email" aria-label="Email khách mời">
        <button type="button" class="btn sm" id="aAddEmail">Thêm</button>
      </div>
      <input type="hidden" id="a_attendees">
    </div>
    <div class="field"><label>Giờ bận ngày đã chọn <span class="meta" id="aFbSrc"></span></label><div id="aFb" class="sch-fb"><p class="meta">Chọn ngày và khách để xem giờ bận.</p></div>
      <div id="aClash" class="mail-warntext"></div></div>
    <div class="field"><label for="a_description">Nội dung / agenda</label><textarea id="a_description" rows="3" maxlength="5000">${esc(v.description)}</textarea></div>
    ${gcal ? `<label class="check-row"><input type="checkbox" id="a_send_updates" ${v.send_updates ? 'checked' : ''}> Google gửi lời mời lịch cho khách</label>`
      : `<p class="meta">Chưa kết nối Google Calendar: lịch được lưu trong hệ thống; sau khi lưu có nút "Thêm vào Google Calendar" và file .ics.
         ${g?.configured ? '<button type="button" class="btn ghost" id="aConnect">Kết nối Google</button>' : ''}</p>`}
    ${appt && !appt.is_organizer && appt.google_event ? '<p class="meta">Bạn không phải người tổ chức: thay đổi được lưu trong hệ thống, lịch Google của người tổ chức cần được họ đồng bộ lại.</p>' : ''}
    <div class="actions"><button type="button" class="btn" id="aCancelF">Huỷ</button><button class="btn primary" id="aSave">${appt ? 'Lưu thay đổi' : 'Đặt lịch'}</button></div>
  </form>`);

  const form = $('fAppt');
  const kindNow = () => $('a_kind').value;
  const candNow = () => candList.find((c) => c.id === $('a_candidate_id').value) || (appt?.candidate?.id === $('a_candidate_id').value ? appt.candidate : null) || (candidate?.id === $('a_candidate_id').value ? candidate : null);

  const refreshKind = () => {
    const iv = kindNow() === 'interview';
    $('aCandF').classList.toggle('hide', !iv);
    $('aAttLabel').textContent = iv ? 'Người phỏng vấn' : 'Khách mời';
    const c = candNow();
    $('a_title').placeholder = iv ? `Để trống: Phỏng vấn ${c?.full_name || '<ứng viên>'}${c?.job?.title ? ' – ' + c.job.title : ''}` : 'vd: Họp onboarding tuần đầu *';
    att.forEach((x) => { if (x.role !== 'candidate') x.role = iv ? 'interviewer' : 'guest'; });
    drawChips();
    fbSoon();
  };
  const drawChips = () => {
    $('aAttList').innerHTML = att.map((x, i) => `<span class="sch-chip" title="${esc(x.email)}">${esc(x.name || x.email)}
      <button type="button" class="btn ghost" data-rm="${i}" aria-label="Bỏ ${esc(x.email)}">×</button></span>`).join('')
      || '<span class="meta">Chưa có ai — chọn nhân sự hoặc nhập email.</span>';
    $('aAttList').querySelectorAll('[data-rm]').forEach((b) => { b.onclick = () => { att.splice(Number(b.dataset.rm), 1); drawChips(); fbSoon(); }; });
  };
  const addAtt = (email, name = '') => {
    email = String(email || '').trim().toLowerCase();
    if (!EMAIL_RE.test(email)) return toast('Email chưa hợp lệ');
    if (att.length >= 50) return toast('Tối đa 50 khách mời.');
    if (att.some((x) => x.email === email)) return toast('Đã có trong danh sách');
    att.push({ email, name, role: kindNow() === 'interview' ? 'interviewer' : 'guest' });
    drawChips();
    fbSoon();
  };
  if ($('aEmp')) $('aEmp').onchange = (e) => { const o = e.target.selectedOptions[0]; if (o?.value) addAtt(o.value, o.dataset.name || ''); e.target.value = ''; };
  $('aAddEmail').onclick = () => { addAtt($('aEmail').value); $('aEmail').value = ''; };
  $('aEmail').onkeydown = (e) => { if (e.key === 'Enter') { e.preventDefault(); $('aAddEmail').click(); } };
  $('a_kind').onchange = refreshKind;
  $('a_candidate_id').onchange = () => { refreshKind(); };
  if ($('aConnect')) $('aConnect').onclick = () => connectGoogle(['calendar', 'freebusy', 'gmail'], '/schedule');
  $('a_online').onchange = () => $('aMeetHint').classList.toggle('hide', gcal || !$('a_online').checked);
  $('a_online').onchange();
  form.querySelectorAll('[data-dur]').forEach((b) => {
    b.onclick = () => { $('a_ends_at').value = fromMin(Math.min(toMin($('a_start').value || '09:00') + Number(b.dataset.dur), 23 * 60 + 55)); markDur(); drawFb(); };
  });
  const markDur = () => {
    const d = toMin($('a_ends_at').value) - toMin($('a_start').value);
    form.querySelectorAll('[data-dur]').forEach((b) => b.classList.toggle('on', Number(b.dataset.dur) === d));
  };
  // Đổi giờ bắt đầu: giữ nguyên thời lượng.
  let lastStart = $('a_start').value;
  $('a_start').onchange = () => {
    const d = toMin($('a_ends_at').value) - toMin(lastStart);
    if ($('a_start').value && d > 0) $('a_ends_at').value = fromMin(Math.min(toMin($('a_start').value) + d, 23 * 60 + 55));
    lastStart = $('a_start').value;
    markDur(); drawFb();
  };
  $('a_ends_at').onchange = () => { markDur(); drawFb(); };
  $('a_starts_at').onchange = () => fbSoon();
  $('aCancelF').onclick = () => { closeAll(); onDone?.(); };

  /* ---- giờ bận ---- */
  let fb = null;
  let fbTimer = null;
  let fbSeq = 0;
  const fbPeople = () => {
    const rows = [{ email: (session.me?.email || '').toLowerCase(), name: 'Bạn (người tổ chức)' }];
    const c = kindNow() === 'interview' ? candNow() : null;
    if (c?.email) rows.push({ email: c.email.toLowerCase(), name: `${c.full_name} (ứng viên)` });
    att.forEach((x) => rows.push({ email: x.email, name: x.name || x.email }));
    return rows.filter((x, i, a) => x.email && a.findIndex((y) => y.email === x.email) === i);
  };
  function fbSoon() { clearTimeout(fbTimer); fbTimer = setTimeout(loadFb, 350); }
  async function loadFb() {
    const day = $('a_starts_at')?.value;
    const ppl = fbPeople();
    if (!day || !ppl.length) return;
    const seq = ++fbSeq;
    try {
      const r = await post('/api/appointments/free-busy', { emails: ppl.map((p) => p.email), date: day, exclude_id: appt?.id || null });
      if (seq !== fbSeq || !$('aFb')) return;
      fb = r;
      $('aFbSrc').textContent = r.source === 'google' ? '· theo Google Calendar + lịch trong hệ thống'
        : r.google_error ? `· chỉ theo lịch trong hệ thống (Google: ${r.google_error})` : '· chỉ theo lịch trong hệ thống (chưa cấp quyền xem giờ bận Google)';
      drawFb();
    } catch (err) {
      if ($('aFb')) $('aFb').innerHTML = `<p class="meta">Không lấy được giờ bận: ${esc(err.message)}</p>`;
    }
  }
  function drawFb() {
    if (!fb || !$('aFb')) return;
    const names = Object.fromEntries(fbPeople().map((p) => [p.email, p.name]));
    const s = toMin($('a_start').value || '0:0');
    const e = toMin($('a_ends_at').value || '0:0');
    const sameDay = fb.date === $('a_starts_at').value;
    const clashes = [];
    const scale = [...Array(H1 - H0 + 1)].map((_, i) => `<span style="left:${(i / (H1 - H0)) * 100}%">${H0 + i}</span>`).join('');
    const rows = fb.people.filter((p) => names[p.email]).map((p) => {
      const segs = p.busy.map((b) => {
        const bs = toMin(hmOf(b.start));
        const be = dOf(b.end) > fb.date ? H1 * 60 : toMin(hmOf(b.end));
        if (sameDay && bs < e && be > s) clashes.push(`${names[p.email]} bận ${hmOf(b.start)}–${hmOf(b.end)}${b.title ? ` (${b.title})` : ''}`);
        const tip = `${hmOf(b.start)}–${hmOf(b.end)} · ${b.source === 'google' ? 'Google Calendar' : b.title || 'Lịch trong hệ thống'}`;
        return `<i class="busy ${b.source === 'google' ? 'g' : 's'}" style="left:${pct(bs)}%;width:${Math.max(pct(be) - pct(bs), 0.8)}%" title="${esc(tip)}"></i>`;
      }).join('');
      return `<div class="sch-fb-row"><span class="sch-fb-name" title="${esc(p.error ? `${p.email} — ${p.error}` : p.email)}">${p.error ? '<span class="sch-fb-err">? </span>' : ''}${esc(names[p.email])}</span>
        <div class="sch-fb-bar" data-email="${esc(p.email)}">${segs}${sameDay && e > s ? `<b class="sel" style="left:${pct(s)}%;width:${Math.max(pct(e) - pct(s), 0.8)}%"></b>` : ''}</div></div>`;
    }).join('');
    $('aFb').innerHTML = `<div class="sch-fb-scale">${scale}</div>${rows}
      <p class="meta sch-fb-legend"><i class="busy g"></i> bận (Google) <i class="busy s"></i> lịch trong hệ thống <b class="sel"></b> giờ đang chọn · bấm vào dải để chọn giờ bắt đầu</p>`;
    $('aClash').textContent = clashes.length ? 'Trùng giờ: ' + clashes.join('; ') : '';
    $('aFb').querySelectorAll('.sch-fb-bar').forEach((bar) => bar.addEventListener('click', (ev) => {
      const r = bar.getBoundingClientRect();
      const min = Math.round((H0 * 60 + ((ev.clientX - r.left) / r.width) * SPAN) / 15) * 15;
      const dur = Math.max(toMin($('a_ends_at').value) - toMin($('a_start').value), 15) || 60;
      $('a_start').value = fromMin(Math.min(min, H1 * 60 - 15));
      $('a_ends_at').value = fromMin(Math.min(toMin($('a_start').value) + dur, 23 * 60 + 55));
      lastStart = $('a_start').value;
      markDur(); drawFb();
    }));
  }

  refreshKind();
  markDur();

  form.onsubmit = (ev) => {
    ev.preventDefault();
    submitting($('aSave'), async () => {
      const day = $('a_starts_at').value;
      const payload = {
        kind: kindNow(),
        title: $('a_title').value.trim() || null,
        candidate_id: kindNow() === 'interview' ? ($('a_candidate_id').value || null) : null,
        job_id: kindNow() === 'interview' ? (candNow()?.job_id || null) : null,
        starts_at: day && $('a_start').value ? `${day}T${$('a_start').value}` : null,
        ends_at: day && $('a_ends_at').value ? `${day}T${$('a_ends_at').value}` : null,
        location: $('a_location').value.trim() || null,
        online: $('a_online').checked,
        attendees: att.map(({ email, name, role }) => ({ email, name: name || null, role })),
        description: $('a_description').value.trim() || null,
      };
      if ($('a_send_updates')) payload.send_updates = $('a_send_updates').checked;
      if (appt?.employee?.id) payload.employee_id = appt.employee.id;
      let res;
      try {
        res = appt ? await patch(`/api/appointments/${appt.id}`, payload) : await post('/api/appointments', payload);
      } catch (err) {
        // lỗi giờ kết thúc hiện dưới ô "Kết thúc", lỗi khách mời dưới danh sách khách
        const errs = { ...err.errors };
        Object.keys(errs).filter((k) => k.startsWith('attendees')).forEach((k) => { errs.attendees = errs[k]; });
        showFieldErrors(form, { errors: errs }, 'a_');
        toast(firstError(err), 6000);
        return;
      }
      afterSave(res, { edited: !!appt, onDone });
    });
  };
}

/** Kết quả sau khi lưu: trạng thái Google, cảnh báo trùng giờ, bước gửi thư mời. */
function afterSave(res, { edited, onDone }) {
  const a = res.data;
  const moved = edited && res.moved;
  const google = {
    synced: `<p class="msg ok">Đã ${edited ? 'cập nhật' : 'tạo'} trên Google Calendar của bạn${a.send_updates && (a.attendees || []).length ? ' — Google đã gửi lời mời / cập nhật cho khách' : ''}.</p>`,
    not_connected: `<p class="meta">Lịch đã lưu trong hệ thống. Bạn chưa kết nối Google Calendar — thêm vào lịch của bạn bằng một trong hai cách:</p>
      <div class="row-actions"><a class="btn" href="${esc(a.gcal_template_url)}" target="_blank" rel="noopener">Thêm vào Google Calendar</a>
      <button type="button" class="btn" id="rIcs">Tải file .ics</button></div>`,
    system_only: '<p class="meta">Đã lưu trong hệ thống.</p>',
    failed: '',
    not_organizer: '',
  }[res.google] || '';
  const conflicts = (res.conflicts || []).map((c) => `<li>${esc(hmOf(c.starts_at))}–${esc(hmOf(c.ends_at))} ${esc(dm(dOf(c.starts_at)))} · ${esc(c.title)}
    <span class="meta">(${esc((c.who || []).join(', '))})</span></li>`).join('');
  const mailLabel = moved ? 'Soạn thư báo đổi giờ' : edited ? 'Gửi thư' : 'Soạn thư mời';

  openModal(edited ? 'Đã lưu lịch hẹn' : 'Đã đặt lịch hẹn', `
    <p><b>${esc(a.title)}</b><br>${esc(a.when)}${a.meet_url ? `<br>Google Meet: <a href="${esc(a.meet_url)}" target="_blank" rel="noopener">${esc(a.meet_url)}</a>` : ''}</p>
    ${google}
    ${res.warning ? `<div class="panel sch-warn"><p class="meta">${esc(res.warning)}</p>
      ${a.can_sync && res.google === 'failed' ? '<button type="button" class="btn sm" id="rSync">Thử đồng bộ lại</button>' : ''}</div>` : ''}
    ${conflicts ? `<div class="panel sch-warn"><b>Trùng giờ với lịch khác</b> <span class="meta">(vẫn lưu — kiểm tra lại nếu cần)</span><ul class="sch-conf">${conflicts}</ul></div>` : ''}
    <div class="actions">
      ${a.google_html_link ? `<a class="btn" href="${esc(a.google_html_link)}" target="_blank" rel="noopener">Mở Google Calendar</a>` : ''}
      <button type="button" class="btn" id="rDone">Xong</button>
      ${a.can_manage ? `<button type="button" class="btn primary" id="rMail">${esc(mailLabel)}</button>` : ''}
    </div>`);
  if ($('rIcs')) $('rIcs').onclick = () => downloadFile(`/api/appointments/${a.id}/ics`, 'lich-hen.ics').catch((err) => toast(err.message, 6000));
  if ($('rSync')) {
    $('rSync').onclick = () => submitting($('rSync'), async () => {
      try { afterSave({ ...(await post(`/api/appointments/${a.id}/sync`)), moved }, { edited, onDone }); } catch (err) { toast(err.message, 7000); }
    });
  }
  $('rDone').onclick = () => { closeAll(); onDone?.(); };
  if ($('rMail')) $('rMail').onclick = () => composeAppointmentMail(a, { purpose: moved ? 'reschedule' : 'invite', onDone });
}

/* =================== THƯ MỜI / BÁO ĐỔI GIỜ / BÁO HUỶ =================== */
export async function composeAppointmentMail(a, { purpose = 'invite', onDone = null } = {}) {
  let d;
  try { d = await post(`/api/appointments/${a.id}/mail/draft`, { purpose }); } catch (err) { return toast(err.message, 6000); }
  const g = await googleStatus().catch(() => null);
  const ch = d.channels;
  const title = { invite: 'Gửi thư mời', reschedule: 'Gửi thư báo đổi giờ', cancel: 'Gửi thư báo huỷ' }[d.purpose] || 'Gửi thư';
  const via = ch.gmail ? `Gửi từ Gmail của bạn (${ch.gmail_email}), kèm file lịch .ics — thư nằm trong hộp "Đã gửi" của bạn.`
    : ch.smtp ? `Gửi qua máy chủ thư (${ch.smtp_from})${ch.test_mode ? ' — chế độ thử: thư chỉ ghi log, không tới người nhận' : ''}.`
      : 'Chưa có kênh gửi từ máy chủ: bấm "Mở Gmail soạn sẵn" (không đính kèm được file .ics), hoặc kết nối Gmail để gửi thẳng.';

  openModal(title, `
    <div class="field"><label for="mTpl">Mẫu thư</label><select id="mTpl">${d.templates.map((t) => `<option value="${esc(t.key)}" ${t.key === d.template_key ? 'selected' : ''}>${esc(t.name)}</option>`).join('')}</select></div>
    <div class="row2">
      <div class="field"><label for="m_to">Gửi tới *</label><input id="m_to" value="${esc(d.to)}" placeholder="email@..., có thể nhiều địa chỉ"></div>
      <div class="field"><label for="m_cc">CC</label><input id="m_cc" placeholder="không bắt buộc"></div>
    </div>
    <div class="field"><label for="m_subject">Tiêu đề</label><input id="m_subject" value="${esc(d.subject)}"></div>
    <div class="field"><label for="m_body">Nội dung</label><textarea id="m_body" rows="13">${esc(d.body)}</textarea></div>
    <div id="mWarn" class="meta mail-warntext"></div>
    ${ch.gmail || ch.smtp ? `<label class="check-row"><input type="checkbox" id="mIcs" checked> Đính kèm file lịch (${esc(d.ics_filename)})</label>` : ''}
    <p class="meta">${esc(via)}${!ch.gmail && g?.configured ? ' <button type="button" class="btn ghost" id="mConnect">Kết nối Gmail</button>' : ''}</p>
    <div class="actions">
      <button type="button" class="btn" id="mClose">Đóng</button>
      <button type="button" class="btn" id="mCompose">Mở Gmail soạn sẵn</button>
      ${ch.gmail && ch.smtp ? '<button type="button" class="btn" id="mSmtp">Gửi qua máy chủ</button>' : ''}
      ${ch.gmail || ch.smtp ? `<button type="button" class="btn primary" id="mSend">${ch.gmail ? 'Gửi qua Gmail' : 'Gửi ngay'}</button>` : ''}
    </div>`);

  const warn = (x) => {
    $('mWarn').textContent = [...(x.warnings || []),
      ...(x.missing?.length ? [`Thiếu dữ liệu: ${x.missing.join(', ')} (hiện dấu "…", sửa tay trước khi gửi)`] : [])].join(' · ');
  };
  warn(d);
  $('mTpl').onchange = async () => {
    const k = $('mTpl').value;
    try {
      const x = await post(`/api/appointments/${a.id}/mail/draft`, { purpose: d.purpose, template_key: k });
      if ($('mTpl')?.value !== k) return;
      $('m_subject').value = x.subject; $('m_body').value = x.body; warn(x);
    } catch (err) { toast(err.message, 6000); }
  };
  if ($('mConnect')) $('mConnect').onclick = () => connectGoogle(['calendar', 'freebusy', 'gmail'], '/schedule');
  $('mClose').onclick = () => { closeAll(); onDone?.(); };
  const row = (via2) => ({
    to: $('m_to').value.trim(), cc: $('m_cc').value.trim() || null, subject: $('m_subject').value.trim(), body: $('m_body').value,
    template_key: $('mTpl').value || null, purpose: d.purpose, via: via2, attach_ics: $('mIcs') ? $('mIcs').checked : false,
  });
  const valid = () => {
    const to = $('m_to').value.split(/[,;]/).map((s) => s.trim()).filter(Boolean);
    if (!to.length || !to.every((x) => EMAIL_RE.test(x))) { toast('Email người nhận chưa hợp lệ'); return false; }
    if (!$('m_subject').value.trim()) { toast('Chưa có tiêu đề'); return false; }
    return true;
  };
  const send = (btn, via2) => submitting(btn, async () => {
    if (!valid()) return;
    try {
      const r = await post(`/api/appointments/${a.id}/mail/send`, row(via2));
      toast(`Đã gửi tới ${$('m_to').value.trim()} (${r.channel === 'gmail_api' ? 'Gmail' : 'máy chủ thư'})`, 4000);
      closeAll();
      onDone?.();
    } catch (err) {
      toast(err.code === 'send_failed' ? err.message : firstError(err), 8000);
    }
  });
  if ($('mSend')) $('mSend').onclick = () => send($('mSend'), ch.gmail ? 'gmail_api' : 'smtp');
  if ($('mSmtp')) $('mSmtp').onclick = () => send($('mSmtp'), 'smtp');
  $('mCompose').onclick = () => {
    if ($('mCompose').disabled || !valid()) return;
    const r = row('compose');
    const u = new URL('https://mail.google.com/mail/');
    u.searchParams.set('view', 'cm'); u.searchParams.set('fs', '1');
    if (session.me?.email) u.searchParams.set('authuser', session.me.email);
    u.searchParams.set('to', r.to);
    if (r.cc) u.searchParams.set('cc', r.cc);
    u.searchParams.set('su', r.subject);
    u.searchParams.set('body', r.body);
    const w = window.open(u.toString(), '_blank');
    if (!w) return toast('Trình duyệt chặn cửa sổ mới — cho phép popup rồi thử lại', 6000);
    try { w.opener = null; } catch { /* khác origin */ }
    submitting($('mCompose'), async () => {
      try { await post(`/api/appointments/${a.id}/mail/send`, r); toast('Đã mở Gmail và ghi vào lịch sử'); } catch (err) { toast('Mở Gmail OK nhưng ghi lịch sử lỗi: ' + firstError(err), 6000); }
      closeAll();
      onDone?.();
    });
  };
}

/* =================== KHỐI "LỊCH HẸN" TRONG HỒ SƠ ỨNG VIÊN =================== */
/** Vẽ lịch sắp tới / đã qua của một ứng viên vào host. back: mở lại hồ sơ ứng viên khi bấm "Quay lại". */
export async function renderCandidateAppointments(host, candidate, { back = null } = {}) {
  if (!host) return;
  host.innerHTML = '<p class="meta">Đang tải lịch hẹn...</p>';
  let rows;
  try { rows = (await get('/api/appointments' + qs({ candidate_id: candidate.id }))).data; } catch (err) { host.innerHTML = `<p class="meta">${esc(err.message)}</p>`; return; }
  if (!host.isConnected) return;
  const now = new Date();
  const upcoming = rows.filter((a) => a.status === 'scheduled' && new Date(a.ends_at) > now);
  const past = rows.filter((a) => !upcoming.includes(a)).reverse();
  const li = (a) => `<div class="sch-item sch-k-${esc(a.kind)}${a.status === 'cancelled' ? ' st-cancelled' : ''}" data-appt="${esc(a.id)}" tabindex="0">
    <div class="sch-item-when">${esc(a.when)}</div><div class="sch-item-title">${esc(a.title)}</div>
    <div class="tags">${kindTag(a)}${statusTag(a)}${a.status === 'scheduled' ? syncTag(a) : ''}</div></div>`;
  host.innerHTML = rows.length
    ? `${upcoming.length ? `<div class="meta sch-sub">Sắp tới</div>${upcoming.map(li).join('')}` : ''}
       ${past.length ? `<div class="meta sch-sub">Đã qua / đã huỷ</div>${past.map(li).join('')}` : ''}`
    : '<div class="empty">Chưa có lịch hẹn</div>';
  host.querySelectorAll('[data-appt]').forEach((el) => {
    const open = () => openAppointment(el.dataset.appt, { back });
    el.addEventListener('click', open);
    el.addEventListener('keydown', (e) => { if (e.key === 'Enter') open(); });
  });
}
