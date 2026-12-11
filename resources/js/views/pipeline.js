/* Tuyển dụng (kanban) — chuyển từ viewPipeline/candCard/openAddCandidate/openCandidate của app cũ (index.html:478-668). */
import { del, get, patch, post } from '../core/api.js';
import { CV_MAX_BYTES, extractText, pickFile } from '../core/cvtext.js';
import { addDays, dayDiff, today } from '../core/dates.js';
import { $, closeAll, confirmBox, esc, fmtDate, fmtDateTime, openDrawer, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { wireXlsx, xlsxBar } from '../core/excel.js';
import { downloadFile, openFileViewer } from '../core/fileviewer.js';
import { fieldsHTML, readFields } from '../core/forms.js';
import { perm } from '../core/session.js';
import { composeEmail, offerForm } from './mail.js';
import { openAppointmentForm, renderCandidateAppointments } from './schedule.js';


/** Trạng thái của màn hình (một màn hình kanban tại một thời điểm). */
const st = { stages: [], jobs: [], candidates: [], q: '', job: '', showClosed: false, drag: null, reload: null, mode: 'board', tag: '', due: false };

const stageLabel = (key) => st.stages.find((s) => s.key === key)?.label || key || '-';
const statusLabel = (s) => (s === 'rejected' ? 'đã loại' : 'đã rút');

export const CAND_SPEC = () => [
  { k: 'full_name', label: 'Họ tên *' },
  { k: 'email', label: 'Email' },
  { k: 'phone', label: 'Điện thoại' },
  { k: 'current_title', label: 'Chức danh hiện tại' },
  { k: 'current_company', label: 'Công ty hiện tại' },
  { k: 'years_experience', label: 'Số năm kinh nghiệm', type: 'number', step: '0.1' },
  { k: 'source', label: 'Nguồn' },
  { k: 'job_id', label: 'Vị trí ứng tuyển', type: 'select', opts: [['', '— chưa gán —'], ...st.jobs.map((j) => [j.id, j.title])] },
  { k: 'stage', label: 'Vòng', type: 'select', opts: st.stages.map((s) => [s.key, s.label]) },
  { k: 'skills_text', label: 'Kỹ năng (cách nhau bằng dấu phẩy)', wide: true },
];
/** Giá trị form → payload API (kỹ năng: chuỗi phẩy → mảng). */
const toCand = (o) => {
  const { skills_text, ...r } = o;
  return { ...r, skills: skills_text ? skills_text.split(',').map((s) => s.trim()).filter(Boolean) : [] };
};
const fromCand = (c) => ({ ...c, skills_text: (c.skills || []).join(', ') });

function daysAgo(ts) {
  const n = Math.floor((Date.now() - new Date(ts)) / 86400000);
  return n <= 0 ? 'hôm nay' : n + ' ngày';
}
function shade(i, n) {
  const p = n > 1 ? i / (n - 1) : 0;
  const g = Math.round(245 + (0 - 245) * p);
  return { bg: `rgb(${g},${g},${g})`, fg: p > 0.45 ? '#fff' : '#000' };
}
const jobTitle = (c) => c.job?.title || st.jobs.find((j) => j.id === c.job_id)?.title || '';

export async function renderPipeline(view, toolbar) {
  Object.assign(st, { q: '', job: '', showClosed: false, drag: null, mode: 'board', tag: '', due: false });
  const canCreate = perm('candidates', 'create');
  toolbar.innerHTML = `
    <select id="jobFilter" aria-label="Lọc theo vị trí"><option value="">Tất cả vị trí</option></select>
    <input type="search" id="pq" placeholder="Tìm tên, email, skill, công ty...">
    <label class="check" id="showClosedWrap"><input type="checkbox" id="showClosed"> Hiện ứng viên đã loại / rút</label>
    <button class="btn" id="btnPool" aria-pressed="false" title="Ứng viên được giữ hồ sơ cho đợt tuyển sau">Pool dự phòng <b id="poolN"></b></button>
    <span class="spacer"></span>
    ${canCreate ? '<button class="btn" id="btnUpload">Tải CV lên</button><button class="btn primary" id="btnAddCand">+ Ứng viên</button>' : ''}
    ${xlsxBar('candidates', { module: 'candidates' })}`;

  $('jobFilter').onchange = (e) => { st.job = e.target.value; draw(view); };
  $('pq').oninput = (e) => { st.q = e.target.value.trim().toLowerCase(); draw(view); };
  $('showClosed').onchange = (e) => { st.showClosed = e.target.checked; draw(view); };
  $('btnPool').onclick = () => { st.mode = st.mode === 'pool' ? 'board' : 'pool'; draw(view); };
  if ($('btnAddCand')) $('btnAddCand').onclick = () => openAddCandidate();
  if ($('btnUpload')) $('btnUpload').onclick = () => uploadAndParse();

  st.reload = async () => {
    const [stages, cands, jobs] = await Promise.all([
      get('/api/stages'), get('/api/candidates'),
      get('/api/jobs').catch(() => ({ data: [] })), // không có quyền xem vị trí: bỏ bộ lọc, vẫn xem được ứng viên
    ]);
    const sel = $('jobFilter');
    if (!sel) return; // đã chuyển sang tab khác trong lúc chờ
    st.stages = stages.data;
    st.candidates = cands.data;
    st.jobs = jobs.data;
    sel.innerHTML = '<option value="">Tất cả vị trí</option>' + st.jobs.map((j) =>
      `<option value="${esc(j.id)}" ${st.job === j.id ? 'selected' : ''}>${esc(j.title)}</option>`).join('');
    draw(view);
  };
  wireXlsx(toolbar, () => st.reload());
  await st.reload();
}

function visible() {
  const hit = (c) => !st.q || [c.full_name, c.email, c.phone, c.current_title, c.current_company, (c.skills || []).join(' ')]
    .join(' ').toLowerCase().includes(st.q);
  return st.candidates.filter((c) => (st.showClosed || c.status === 'active') && (!st.job || c.job_id === st.job) && hit(c));
}

function draw(view) {
  const n = st.candidates.filter((c) => c.pool_at).length;
  if ($('poolN')) $('poolN').textContent = n ? `(${n})` : '';
  $('btnPool')?.classList.toggle('primary', st.mode === 'pool');
  $('btnPool')?.setAttribute('aria-pressed', String(st.mode === 'pool'));
  if ($('showClosedWrap')) $('showClosedWrap').style.display = st.mode === 'pool' ? 'none' : '';
  if (st.mode === 'pool') return drawPool(view);
  const by = Object.fromEntries(st.stages.map((s) => [s.key, []]));
  // Ứng viên có vòng không còn trong danh sách vòng thì không hiện (giống app cũ).
  visible().forEach((c) => by[c.stage]?.push(c));
  const canMove = perm('candidates', 'edit');

  view.innerHTML = `
    <div class="summary">${st.stages.map((s, i) => {
      const { bg, fg } = shade(i, st.stages.length);
      return `<div class="sum" style="background:${bg};color:${fg}"><b>${by[s.key].length}</b><span>${esc(s.label)}</span></div>`;
    }).join('')}</div>
    <div class="board">${st.stages.map((s) => `
      <div class="col" data-stage="${esc(s.key)}">
        <h3><span>${esc(s.label)}</span><span>${by[s.key].length}</span></h3>
        ${by[s.key].map((c) => candCard(c, canMove)).join('') || '<div class="empty">Chưa có ứng viên</div>'}
      </div>`).join('')}</div>`;

  view.querySelectorAll('.card').forEach((el) => {
    el.addEventListener('dragstart', (e) => { st.drag = el.dataset.id; el.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', el.dataset.id); });
    el.addEventListener('dragend', () => { st.drag = null; el.classList.remove('dragging'); });
    el.addEventListener('click', () => openCandidate(el.dataset.id));
    el.addEventListener('keydown', (e) => { if (e.key === 'Enter') openCandidate(el.dataset.id); });
  });
  if (!canMove) return;
  view.querySelectorAll('.col').forEach((col) => {
    col.addEventListener('dragover', (e) => { if (!st.drag) return; e.preventDefault(); col.classList.add('over'); });
    col.addEventListener('dragleave', () => col.classList.remove('over'));
    col.addEventListener('drop', (e) => { e.preventDefault(); col.classList.remove('over'); moveTo(view, st.drag, col.dataset.stage); });
  });
}

/** Thả thẻ sang cột khác: cập nhật ngay trên màn hình, lỗi thì trả về chỗ cũ. */
async function moveTo(view, id, stage) {
  const c = st.candidates.find((x) => x.id === id);
  if (!id || !c || c.stage === stage) return;
  const prev = { stage: c.stage, stage_changed_at: c.stage_changed_at };
  Object.assign(c, { stage, stage_changed_at: new Date().toISOString() });
  draw(view);
  requestAnimationFrame(() => {
    const moved = view.querySelector(`.card[data-id="${CSS.escape(id)}"]`);
    if (moved) { moved.classList.add('landed'); setTimeout(() => moved.classList.remove('landed'), 400); }
  });
  try {
    const r = await patch(`/api/candidates/${id}/stage`, { stage });
    Object.assign(c, r.data);
    toast(c.full_name + ' → ' + stageLabel(stage));
  } catch (err) {
    Object.assign(c, prev);
    draw(view);
    toast('Không đổi được vòng: ' + err.message, 6000);
  }
}

function candCard(c, canMove) {
  const t = [];
  const jt = jobTitle(c);
  if (jt) t.push(`<span class="tag">${esc(jt)}</span>`);
  if (c.years_experience != null) t.push(`<span class="tag">${esc(c.years_experience)} năm</span>`);
  t.push(`<span class="tag">${esc(daysAgo(c.stage_changed_at))}</span>`);
  if (c.status !== 'active') t.push(`<span class="tag warn">${statusLabel(c.status)}</span>`);
  if (c.pool_at) t.push('<span class="tag ok" title="Đã giữ hồ sơ trong pool dự phòng">Pool</span>');
  return `<div class="card" draggable="${canMove ? 'true' : 'false'}" data-id="${esc(c.id)}" tabindex="0">
    <div class="nm">${esc(c.full_name)}</div>
    <div class="sub">${esc([c.current_title, c.current_company].filter(Boolean).join(' · ') || 'Chưa rõ vị trí hiện tại')}</div>
    <div class="tags">${t.join('')}</div></div>`;
}

/* ---------- thêm ứng viên (tay hoặc từ CV đã đọc) ---------- */

function openAddCandidate(prefill = {}, pending = null) {
  // Bỏ cả chuỗi 'null' (một số parser trả về) để trường trống hiện trống.
  const clean = Object.fromEntries(Object.entries(prefill).filter(([, v]) => v != null && v !== '' && v !== 'null'));
  const v = fromCand({ stage: 'new', job_id: st.job || '', ...clean });
  const spec = CAND_SPEC();
  const dup = pending?.dup;
  openModal('Thêm ứng viên', `<form id="fCand" novalidate>
    ${dup ? `<div class="cv-dup">Ứng viên này có thể đã có: <b>${esc(dup.full_name)}</b> (vòng ${esc(stageLabel(dup.stage))}${dup.status !== 'active' ? ' · ' + esc(statusLabel(dup.status)) : ''})<div class="row-actions"><button type="button" class="btn sm" id="cvDupOpen">Mở hồ sơ đã có</button>${pending?.file ? '<button type="button" class="btn sm" id="cvDupUse">Gắn CV vào hồ sơ đã có</button>' : ''}</div></div>` : ''}
    <div class="row2">${fieldsHTML(spec, v, 'm')}</div>
    ${pending?.file ? `<p class="meta">File CV đính kèm: ${esc(pending.file.name)}</p>` : ''}
    <div class="actions"><button type="button" class="btn" id="fCancel">Huỷ</button><button class="btn primary" id="fSave">Lưu</button></div></form>`);
  $('fCancel').onclick = closeAll;
  if (dup) {
    $('cvDupOpen').onclick = () => { closeAll(); openCandidate(dup.id); };
    if ($('cvDupUse')) {
      $('cvDupUse').onclick = () => submitting($('cvDupUse'), async () => {
        try {
          await uploadCv(dup.id, pending.file);
          closeAll();
          toast('Đã gắn CV vào hồ sơ ' + dup.full_name);
          await st.reload?.();
          openCandidate(dup.id);
        } catch (err) { toast(err.first?.('file') || err.message, 6000); }
      });
    }
  }
  const form = $('fCand');
  form.onsubmit = (e) => {
    e.preventDefault();
    submitting($('fSave'), async () => {
      const payload = toCand(readFields(spec, 'm', form));
      if (pending?.text) payload.cv_text = pending.text.slice(0, 20000);
      let created;
      try {
        created = (await post('/api/candidates', payload)).data;
      } catch (err) {
        showFieldErrors(form, err, 'm_');
        if (!Object.keys(err.errors).length) toast('Lỗi lưu: ' + err.message, 6000);
        return;
      }
      if (pending?.file) {
        try { await uploadCv(created.id, pending.file); } catch (err) {
          // Hồ sơ đã tạo nhưng CV chưa lên: mở hộp thử lại thay vì báo "Đã thêm".
          await st.reload?.();
          cvUploadRetryBox(created, pending.file, err);
          return;
        }
      }
      closeAll();
      await st.reload?.();
      toast('Đã thêm ' + created.full_name);
    });
  };
}

function uploadCv(id, file) {
  const fd = new FormData();
  fd.append('file', file);
  return post(`/api/candidates/${id}/cv`, fd);
}

/** Hộp thử tải lại CV khi hồ sơ đã tạo nhưng upload file lỗi. */
function cvUploadRetryBox(created, file, err) {
  openModal('Chưa tải được CV', `<p>Đã tạo hồ sơ <b>${esc(created.full_name)}</b> nhưng tải file CV lên bị lỗi:</p><p class="meta">${esc(err?.first?.('file') || err?.message || 'Lỗi không rõ')}</p><div class="actions"><button type="button" class="btn" id="cvLater">Để sau</button><button type="button" class="btn primary" id="cvRetry">Thử tải lại CV</button></div>`);
  $('cvLater').onclick = closeAll;
  $('cvRetry').onclick = () => submitting($('cvRetry'), async () => {
    try {
      await uploadCv(created.id, file);
      closeAll();
      toast('Đã tải CV lên cho ' + created.full_name);
      await st.reload?.();
    } catch (e2) { cvUploadRetryBox(created, file, e2); }
  });
}

/** Modal tiến trình đọc CV, có nút huỷ. Cờ cancelled để dừng luồng sau mỗi await. */
function cvProgressModal(filename) {
  const state = { cancelled: false };
  openModal('Đang đọc CV', `<p class="meta" id="cvProgMsg">Đang đọc ${esc(filename)}…</p>
    <div class="cv-prog"><span class="cv-spin"></span></div>
    <div class="actions"><button type="button" class="btn" id="cvCancel">Huỷ</button></div>`);
  $('cvCancel').onclick = () => { state.cancelled = true; closeAll(); };
  // Modal bị đóng bởi bất cứ đâu (nút Huỷ, Esc, click scrim) đều coi như đã huỷ.
  state.gone = () => state.cancelled || !$('cvProgMsg');
  return state;
}

/** Tìm ứng viên đã có trùng email hoặc số điện thoại (đã chuẩn hoá) với thông tin rút được. */
function findDupCandidate(fields) {
  const normPhone = (p) => {
    const d = String(p || '').replace(/\D/g, '');
    if (d.startsWith('84') && d.length === 11) return '0' + d.slice(-9);
    if (d.length === 9 && !d.startsWith('0')) return '0' + d; // parser bỏ mất số 0 đầu
    return d;
  };
  const email = String(fields.email || '').trim().toLowerCase();
  const phone = normPhone(fields.phone);
  return st.candidates.find((c) => {
    const cEmail = String(c.email || '').trim().toLowerCase();
    if (email && cEmail && email === cEmail) return true;
    return phone.length >= 9 && normPhone(c.phone) === phone;
  }) || null;
}

/** Cuối luồng đọc CV: kiểm trùng rồi mở form thêm ứng viên (đã điền sẵn). */
function finishCvParse(fields, pending) {
  const dup = findDupCandidate(fields);
  openAddCandidate(fields, dup ? { ...pending, dup } : pending);
}

/** Trình duyệt không rút được chữ: gửi nguyên file lên máy chủ để tách (pdf scan, worker hỏng...). */
async function parseCvOnServer(file, text, state) {
  const msg = $('cvProgMsg');
  if (msg) msg.textContent = 'Trình duyệt không đọc được — đang gửi lên máy chủ…';
  const fd = new FormData();
  fd.append('file', file);
  let data;
  try { data = await post('/api/candidates/parse-cv-file', fd); } catch (err) {
    if (state.gone()) return;
    closeAll();
    // 422: máy chủ báo lý do cụ thể (pdf mật khẩu, không rút được chữ...); còn lại là lỗi chung.
    if (err.status === 422) toast(err.message, 6000);
    else toast('Không đọc được CV (' + err.message + '), nhập tay giúp bạn nhé', 6000);
    return openAddCandidate({}, { file, text: text || undefined });
  }
  if (state.gone()) return;
  const fields = data?.candidate || {};
  if (data?.not_a_cv) toast('File này giống mô tả công việc hơn là CV — kiểm tra lại giúp bạn nhé', 6000);
  else toast('Đã đọc CV trên máy chủ bằng ' + (data?.engine === 'ai' ? 'AI' : 'quy tắc') + ', kiểm tra lại trước khi lưu', 5000);
  finishCvParse(fields, { file, text: data?.text || text });
}

/** "Tải CV lên": đọc chữ trong file (trình duyệt trước, không được thì qua máy chủ) → tách thông tin → mở form đã điền sẵn. */
async function uploadAndParse() {
  const file = await pickFile();
  if (!file) return;
  if (file.size > CV_MAX_BYTES) return toast('File CV tối đa 15 MB.', 5000);
  // cvtext bản hiện tại chưa ném lỗi 'unsupported' nên chặn đuôi lạ ở đây.
  if (!/\.(pdf|docx|txt)$/i.test(file.name)) {
    toast('Chỉ nhận file PDF, DOCX hoặc TXT.', 5000);
    return openAddCandidate({}, { file });
  }
  const state = cvProgressModal(file.name);

  let text = '';
  let readErr = null;
  try { text = await extractText(file); } catch (err) { readErr = err; }
  if (state.gone()) return;
  if (readErr) {
    const code = readErr?.code || ''; // duck-type: cvtext chưa export CvTextError
    if (code === 'pdf_password' || code === 'unsupported') {
      closeAll();
      toast(readErr.message || 'Không đọc được file này.', 6000);
      return openAddCandidate({}, { file });
    }
    // Lỗi còn lại (worker hỏng, lỗi đọc, không có code): thử qua máy chủ.
  }

  if (text.trim().length >= 30) {
    let fields = {};
    try {
      const data = await post('/api/candidates/parse-cv', { text, filename: file.name });
      if (state.gone()) return;
      fields = data?.candidate || {};
      if (data?.not_a_cv) toast('File này giống mô tả công việc hơn là CV — kiểm tra lại giúp bạn nhé', 6000);
      else toast('Đã rút thông tin bằng ' + (data?.engine === 'ai' ? 'AI' : 'quy tắc') + ', kiểm tra lại trước khi lưu', 5000);
    } catch (err) {
      if (state.gone()) return;
      toast('Parse lỗi (' + err.message + '), điền tay giúp bạn nhé', 6000);
    }
    return finishCvParse(fields, { file, text });
  }

  // Ít chữ hoặc rỗng (pdf scan; cvtext cũ không ném no_text): máy chủ xử lý.
  return parseCvOnServer(file, text, state);
}

/* ---------- hồ sơ ứng viên (drawer) ---------- */

function evHTML(e) {
  const label = e.type === 'note' ? 'Ghi chú' : e.type === 'created' ? 'Tạo hồ sơ' : e.type === 'appointment' ? 'Lịch hẹn'
    : e.type === 'pool' ? 'Pool dự phòng'
    : e.type === 'status_change' ? 'Đổi trạng thái: ' + (e.body === 'active' ? 'đang xử lý' : statusLabel(e.body))
      : 'Chuyển vòng: ' + (e.from_stage ? stageLabel(e.from_stage) : '-') + ' → ' + stageLabel(e.to_stage);
  return `<div class="ev"><div class="when">${esc(fmtDateTime(e.created_at))}${e.author ? ' · ' + esc(e.author) : ''}</div>
    <div>${esc(label)}</div>${['note', 'appointment', 'pool'].includes(e.type) ? `<div style="white-space:pre-wrap">${esc(e.body)}</div>` : ''}</div>`;
}
const eventsHTML = (events) => events.map(evHTML).join('') || '<div class="empty">Chưa có hoạt động</div>';

async function openCandidate(id) {
  const known = st.candidates.find((x) => x.id === id);
  openDrawer(known?.full_name || 'Ứng viên', '<p class="empty">Đang tải...</p>');
  let res;
  try { res = await get(`/api/candidates/${id}`); } catch (err) { toast(err.message, 6000); return closeAll(); }
  const c = res.data;
  const canEdit = perm('candidates', 'edit');
  const spec = CAND_SPEC();
  $('dName').textContent = c.full_name;
  $('dBody').innerHTML = `${poolPanelHTML(c, canEdit)}<form id="fCandD" novalidate><div class="row2">${fieldsHTML(spec, fromCand(c))}</div>
    <div class="actions">
      ${perm('candidates', 'delete') ? '<button type="button" class="btn danger" id="dDel">Xoá</button>' : ''}
      ${canEdit ? `<button type="button" class="btn danger" id="dReject">${c.status === 'active' ? 'Loại ứng viên' : 'Mở lại'}</button>` : ''}
      ${canEdit && !c.pool_at ? '<button type="button" class="btn" id="dKeep">Giữ hồ sơ</button>' : ''}
      ${canEdit ? '<button type="button" class="btn" id="dAppt">Đặt lịch phỏng vấn</button>' : ''}
      <button type="button" class="btn" id="dMail">Soạn email</button>
      <button type="button" class="btn" id="dOffer">Tạo offer</button>
      ${canEdit ? '<button class="btn primary" id="dSave">Lưu</button>' : ''}</div></form>
    <hr style="border:none;border-top:1px solid var(--line);margin:18px 0">
    ${perm('candidates', 'comment') ? `<div class="field"><label for="dNote">Thêm ghi chú</label>
      <textarea id="dNote" rows="3" placeholder="Nhận xét phỏng vấn, mức lương mong muốn..."></textarea></div>
      <div class="actions"><button type="button" class="btn" id="dAddNote">Lưu ghi chú</button></div>` : ''}
    <h4 style="margin:18px 0 10px">Lịch hẹn</h4>
    <div id="dAppts"></div>
    <h4 style="margin:18px 0 10px">Lịch sử</h4>
    <div id="dEvents">${eventsHTML(res.events)}</div>
    <div style="margin-top:14px" class="actions" id="dCvBar">
      ${c.cv_path ? `<button type="button" class="btn primary" id="dCv">Xem CV</button><button type="button" class="btn" id="dCvDown">Tải về</button>` : '<span class="meta" style="margin-right:auto">Chưa có file CV</span>'}
      ${canEdit && c.cv_path ? '<button type="button" class="btn danger" id="dCvDel">Xoá CV</button>' : ''}
      ${canEdit ? `<button type="button" class="btn" id="dCvUp">${c.cv_path ? 'Thay CV' : 'Tải CV lên'}</button>` : ''}
    </div>`;

  const form = $('fCandD');
  if (!canEdit) form.querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });
  const reopen = async () => { await st.reload?.(); openCandidate(id); };

  form.onsubmit = (e) => {
    e.preventDefault();
    if (!canEdit) return;
    submitting($('dSave'), async () => {
      try {
        await patch(`/api/candidates/${id}`, toCand(readFields(spec, 'f', form)));
        toast('Đã lưu');
        await reopen();
      } catch (err) { showFieldErrors(form, err, 'f_'); if (!Object.keys(err.errors).length) toast('Lỗi lưu: ' + err.message, 6000); }
    });
  };
  if ($('dReject')) {
    $('dReject').onclick = () => submitting($('dReject'), async () => {
      const rejecting = c.status === 'active';
      try { await patch(`/api/candidates/${id}/status`, { status: rejecting ? 'rejected' : 'active' }); } catch (err) { return toast(err.message, 6000); }
      await st.reload?.();
      // Loại vì hết suất / chưa đúng thời điểm: hỏi giữ hồ sơ cho đợt sau.
      if (rejecting && !c.pool_at && await confirmBox('Giữ hồ sơ?', `Đã loại ${c.full_name}. Giữ hồ sơ vào pool dự phòng để liên hệ lại khi có vị trí phù hợp?`, { ok: 'Giữ hồ sơ' })) {
        return openPoolForm(c, () => openCandidate(id));
      }
      openCandidate(id);
    });
  }
  if ($('dKeep')) $('dKeep').onclick = () => openPoolForm(c, () => openCandidate(id));
  wirePoolPanel(c, () => openCandidate(id));
  if ($('dDel')) {
    $('dDel').onclick = async () => {
      if (!(await confirmBox('Xoá ứng viên', `Xoá ứng viên ${c.full_name}? Lịch sử và file CV bị xoá theo, không khôi phục được.`, { ok: 'Xoá', danger: true }))) return;
      try { await del(`/api/candidates/${id}`); closeAll(); toast('Đã xoá'); st.reload?.(); } catch (err) { toast(err.message, 6000); }
    };
  }
  // Dùng giá trị đang hiện trên form (kể cả chưa lưu), như app cũ.
  $('dMail').onclick = () => composeEmail({ candidate: { ...c, ...toCand(readFields(spec, 'f', form)) } });
  $('dOffer').onclick = () => offerForm(null, { ...c, ...toCand(readFields(spec, 'f', form)) });
  // Lịch hẹn của ứng viên (màn hình Lịch hẹn); sau khi đặt / xem xong thì mở lại hồ sơ này.
  renderCandidateAppointments($('dAppts'), c, { back: () => openCandidate(id) });
  if ($('dAppt')) $('dAppt').onclick = () => openAppointmentForm({ candidate: c, kind: 'interview', onDone: () => openCandidate(id) });
  if ($('dAddNote')) {
    $('dAddNote').onclick = () => submitting($('dAddNote'), async () => {
      const body = $('dNote').value.trim();
      if (!body) return;
      try {
        const r = await post(`/api/candidates/${id}/notes`, { body });
        $('dNote').value = '';
        $('dEvents').innerHTML = eventsHTML(r.events);
        toast('Đã thêm ghi chú');
      } catch (err) { toast('Lỗi: ' + err.message, 6000); }
    });
  }
  if ($('dCv')) $('dCv').onclick = () => openFileViewer({ url: `/api/candidates/${id}/cv`, filename: c.cv_filename, title: `CV — ${c.full_name}` });
  if ($('dCvDown')) $('dCvDown').onclick = () => downloadFile(`/api/candidates/${id}/cv`, c.cv_filename).catch((err) => toast('Lỗi: ' + err.message, 6000));
  if ($('dCvDel')) {
    $('dCvDel').onclick = async () => {
      if (!(await confirmBox('Xoá CV', `Xoá file ${c.cv_filename || 'CV'} của ${c.full_name}?`, { ok: 'Xoá', danger: true }))) return;
      try { await del(`/api/candidates/${id}/cv`); toast('Đã xoá CV'); await reopen(); } catch (err) { toast(err.message, 6000); }
    };
  }
  if ($('dCvUp')) {
    $('dCvUp').onclick = async () => {
      const file = await pickFile();
      if (!file) return;
      if (file.size > CV_MAX_BYTES) return toast('File CV tối đa 15 MB.', 5000);
      try { await uploadCv(id, file); toast('Đã tải CV lên'); await reopen(); } catch (err) { toast(err.first('file') || err.message, 6000); }
    };
  }
}

/* ---------- pool nhân sự dự phòng ("Giữ hồ sơ") ---------- */

const allPoolTags = () => [...new Set(st.candidates.flatMap((c) => c.pool_tags || []))].sort((a, b) => a.localeCompare(b, 'vi'));
const reviewDue = (c) => !!c.pool_review_on && dayDiff(c.pool_review_on) <= 0;

/** Khối thông tin pool ở đầu hồ sơ ứng viên. */
function poolPanelHTML(c, canEdit) {
  if (!c.pool_at) return '';
  const tags = (c.pool_tags || []).map((t) => `<span class="tag">${esc(t)}</span>`).join('');
  return `<div class="pool-box">
    <div class="pool-head"><span class="tag ok">Pool dự phòng</span>
      <span class="meta">Giữ từ ${esc(fmtDate(c.pool_at))}${c.pooler?.name ? ' · ' + esc(c.pooler.name) : ''}
      ${c.pool_review_on ? ` · xem lại <b class="${reviewDue(c) ? 'due' : ''}">${esc(fmtDate(c.pool_review_on))}</b>` : ''}</span>
      ${canEdit ? '<span class="spacer"></span><button type="button" class="btn sm" id="dPoolEdit">Sửa</button><button type="button" class="btn sm" id="dPoolOut">Bỏ khỏi pool</button>' : ''}</div>
    ${tags ? `<div class="tags">${tags}</div>` : ''}
    ${c.pool_note ? `<div class="pool-note">${esc(c.pool_note)}</div>` : ''}
  </div>`;
}

function wirePoolPanel(c, after) {
  if ($('dPoolEdit')) $('dPoolEdit').onclick = () => openPoolForm(c, after);
  if ($('dPoolOut')) $('dPoolOut').onclick = () => removeFromPool(c, after);
}

/** Form giữ hồ sơ / sửa thông tin pool: nhóm vị trí phù hợp, ghi chú, ngày xem lại. */
function openPoolForm(c, after) {
  const known = allPoolTags();
  const editing = !!c.pool_at;
  openModal(editing ? `Pool dự phòng — ${c.full_name}` : `Giữ hồ sơ — ${c.full_name}`, `<form id="fPool" novalidate>
    <p class="meta" style="margin-top:0">Hồ sơ được giữ trong pool nhân sự dự phòng, không phụ thuộc vòng hay trạng thái: ứng viên đã loại vẫn được giữ để liên hệ lại khi có vị trí phù hợp.</p>
    <div class="field"><label for="p_tags">Phù hợp cho (vị trí / nhóm kỹ năng, cách nhau bằng dấu phẩy)</label>
      <input id="p_tags" list="pTagList" value="${esc((c.pool_tags || []).join(', ') || (editing ? '' : jobTitle(c)))}" placeholder="vd: Data Analyst, BI, Kế toán">
      <datalist id="pTagList">${known.map((t) => `<option value="${esc(t)}">`).join('')}</datalist></div>
    <div class="field"><label for="p_note">Ghi chú</label>
      <textarea id="p_note" rows="3" placeholder="Điểm mạnh, mức lương mong muốn, lý do chưa nhận lần này...">${esc(c.pool_note || '')}</textarea></div>
    <div class="field"><label for="p_review_on">Xem lại vào ngày (tuỳ chọn)</label>
      <input id="p_review_on" type="date" value="${esc(c.pool_review_on || '')}">
      <div class="row-actions" style="margin-top:6px">${[[90, '3 tháng'], [180, '6 tháng'], [365, '1 năm']].map(([d, l]) =>
        `<button type="button" class="btn sm" data-days="${d}">${l}</button>`).join('')}</div></div>
    <div class="actions"><button type="button" class="btn" id="pCancel">Huỷ</button>
      <button class="btn primary" id="pSave">${editing ? 'Lưu' : 'Giữ hồ sơ'}</button></div></form>`);
  const form = $('fPool');
  form.querySelectorAll('[data-days]').forEach((b) => { b.onclick = () => { $('p_review_on').value = addDays(today(), Number(b.dataset.days)); }; });
  $('pCancel').onclick = () => { closeAll(); after?.(); };
  form.onsubmit = (e) => {
    e.preventDefault();
    submitting($('pSave'), async () => {
      try {
        const r = await post(`/api/candidates/${c.id}/pool`, {
          tags: $('p_tags').value.split(',').map((t) => t.trim()).filter(Boolean),
          note: $('p_note').value, review_on: $('p_review_on').value || null,
        });
        toast(r.message);
        closeAll();
        await st.reload?.();
        after?.();
      } catch (err) { showFieldErrors(form, err, 'p_'); if (!Object.keys(err.errors).length) toast(err.message, 6000); }
    });
  };
}

async function removeFromPool(c, after) {
  if (!(await confirmBox('Bỏ khỏi pool dự phòng', `Bỏ ${c.full_name} khỏi pool dự phòng? Hồ sơ ứng viên vẫn giữ nguyên.`, { ok: 'Bỏ khỏi pool', danger: true }))) {
    return after?.();
  }
  try { const r = await del(`/api/candidates/${c.id}/pool`); toast(r.message); await st.reload?.(); after?.(); } catch (err) { toast(err.message, 6000); }
}

/** Đưa ứng viên trong pool vào một vị trí đang tuyển: mở lại hồ sơ (đang xử lý) ở vòng đã chọn. */
function openReactivate(c) {
  const jobs = st.jobs.filter((j) => j.is_open !== false);
  openModal(`Đưa vào vị trí — ${c.full_name}`, `<form id="fReact" novalidate>
    <div class="field"><label for="rJob">Vị trí *</label><select id="rJob">
      <option value="">— chọn vị trí đang tuyển —</option>${jobs.map((j) => `<option value="${esc(j.id)}">${esc(j.title)}</option>`).join('')}</select></div>
    <div class="field"><label for="rStage">Vòng</label><select id="rStage">${st.stages.map((s) => `<option value="${esc(s.key)}" ${s.key === 'new' ? 'selected' : ''}>${esc(s.label)}</option>`).join('')}</select></div>
    <label class="check"><input type="checkbox" id="rOut"> Bỏ khỏi pool dự phòng (thường để lại tới khi tuyển xong)</label>
    <div class="actions"><button type="button" class="btn" id="rCancel">Huỷ</button><button class="btn primary" id="rSave">Đưa vào vị trí</button></div></form>`);
  $('rCancel').onclick = closeAll;
  $('fReact').onsubmit = (e) => {
    e.preventDefault();
    if (!$('rJob').value) return toast('Chọn vị trí', 4000);
    submitting($('rSave'), async () => {
      try {
        await patch(`/api/candidates/${c.id}`, { job_id: $('rJob').value, stage: $('rStage').value, status: 'active' });
        if ($('rOut').checked) await del(`/api/candidates/${c.id}/pool`);
        closeAll();
        toast(`${c.full_name} → ${jobs.find((j) => j.id === $('rJob')?.value)?.title || 'vị trí mới'}`);
        await st.reload?.();
      } catch (err) { toast(err.message, 6000); }
    });
  };
}

function drawPool(view) {
  const hit = (c) => !st.q || [c.full_name, c.email, c.phone, c.current_title, c.current_company, c.pool_note,
    (c.skills || []).join(' '), (c.pool_tags || []).join(' ')].join(' ').toLowerCase().includes(st.q);
  const rows = st.candidates.filter((c) => c.pool_at && (!st.job || c.job_id === st.job) && hit(c)
    && (!st.tag || (c.pool_tags || []).includes(st.tag)) && (!st.due || reviewDue(c)))
    .sort((a, b) => String(b.pool_at).localeCompare(String(a.pool_at)));
  const tags = allPoolTags();
  const dueN = st.candidates.filter((c) => c.pool_at && reviewDue(c)).length;
  const canEdit = perm('candidates', 'edit');

  view.innerHTML = `<div class="pool-bar">
      <select id="poolTag" aria-label="Lọc theo nhóm phù hợp"><option value="">Mọi nhóm phù hợp</option>
        ${tags.map((t) => `<option ${st.tag === t ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select>
      <label class="check"><input type="checkbox" id="poolDue" ${st.due ? 'checked' : ''}> Đến hạn xem lại (${dueN})</label>
      <span class="meta">${rows.length} hồ sơ · tìm theo tên, kỹ năng, ghi chú ở ô tìm kiếm phía trên</span></div>
    ${rows.length ? `<div class="pool-grid">${rows.map((c) => `
      <div class="pool-card" data-id="${esc(c.id)}">
        <div class="pool-top"><button type="button" class="linklike nm" data-open="${esc(c.id)}">${esc(c.full_name)}</button>
          ${c.status !== 'active' ? `<span class="tag warn">${statusLabel(c.status)}</span>` : `<span class="tag">${esc(stageLabel(c.stage))}</span>`}</div>
        <div class="sub">${esc([c.current_title, c.current_company].filter(Boolean).join(' · ') || 'Chưa rõ vị trí hiện tại')}
          ${c.years_experience != null ? ' · ' + esc(c.years_experience) + ' năm' : ''}</div>
        ${(c.pool_tags || []).length ? `<div class="tags">${c.pool_tags.map((t) => `<span class="tag ok">${esc(t)}</span>`).join('')}</div>` : ''}
        ${(c.skills || []).length ? `<div class="meta">${esc(c.skills.slice(0, 8).join(', '))}</div>` : ''}
        ${c.pool_note ? `<div class="pool-note">${esc(c.pool_note)}</div>` : ''}
        <div class="meta">Giữ ${esc(fmtDate(c.pool_at))}${c.pooler?.name ? ' · ' + esc(c.pooler.name) : ''}${jobTitle(c) ? ' · từng ứng tuyển ' + esc(jobTitle(c)) : ''}
          ${c.pool_review_on ? ` · xem lại <b class="${reviewDue(c) ? 'due' : ''}">${esc(fmtDate(c.pool_review_on))}</b>` : ''}</div>
        <div class="row-actions">
          <button type="button" class="btn sm" data-open="${esc(c.id)}">Mở hồ sơ</button>
          ${canEdit ? `<button type="button" class="btn sm" data-react="${esc(c.id)}">Đưa vào vị trí</button>
          <button type="button" class="btn sm" data-out="${esc(c.id)}">Bỏ khỏi pool</button>` : ''}
          ${c.email ? `<button type="button" class="btn sm" data-mail="${esc(c.id)}">Soạn email</button>` : ''}
        </div></div>`).join('')}</div>`
    : `<div class="empty">${st.candidates.some((c) => c.pool_at) ? 'Không có hồ sơ khớp bộ lọc.' : 'Chưa có hồ sơ nào trong pool. Mở hồ sơ ứng viên → "Giữ hồ sơ".'}</div>`}`;

  $('poolTag').onchange = (e) => { st.tag = e.target.value; draw(view); };
  $('poolDue').onchange = (e) => { st.due = e.target.checked; draw(view); };
  const find = (id) => st.candidates.find((x) => x.id === id);
  view.querySelectorAll('[data-open]').forEach((b) => { b.onclick = () => openCandidate(b.dataset.open); });
  view.querySelectorAll('[data-react]').forEach((b) => { b.onclick = () => openReactivate(find(b.dataset.react)); });
  view.querySelectorAll('[data-out]').forEach((b) => { b.onclick = () => removeFromPool(find(b.dataset.out)); });
  view.querySelectorAll('[data-mail]').forEach((b) => { b.onclick = () => composeEmail({ candidate: find(b.dataset.mail) }); });
}
