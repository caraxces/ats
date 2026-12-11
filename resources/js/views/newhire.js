/*
 * Nhân sự mới — onboarding + thử việc. Chuyển từ viewNewHires/openOnboarding/showTemplates/openReviewForm/
 * confirmProbation của app cũ (index.html:831-962, 1008-1047). Số liệu thẻ (tiến độ, hạn thử việc, đánh giá
 * mới nhất, có được xác nhận không) do server tính theo phạm vi người xem: GET /api/newhire.
 */
import { del, get, patch, post } from '../core/api.js';
import { dayDiff, today } from '../core/dates.js';
import { $, closeAll, confirmBox, esc, fmtDate, openDrawer, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { wireXlsx, xlsxBar } from '../core/excel.js';
import { fieldsHTML, readFields } from '../core/forms.js';
import { navigate } from '../core/router.js';
import { isHR } from '../core/session.js';

export const READY = true;

/** Trạng thái của tab đang mở (một tab một lúc). */
const st = { data: null, q: '', reload: null, empOptions: null };

const RESULT = () => st.data?.results || {};
const CRITERIA = () => Object.entries(st.data?.criteria || {});
const can = (k) => !!st.data?.can?.[k];

export async function renderNewHires(view, toolbar) {
  st.q = '';
  st.empOptions = null;
  const draw = () => drawView(view);
  st.reload = async () => {
    [st.data, st.forms] = await Promise.all([get('/api/newhire'),
      get('/api/newhire-forms').then((r) => r.data).catch(() => [])]);
    drawToolbar(toolbar, draw); draw();
  };
  await st.reload();
}

function drawToolbar(toolbar, draw) {
  if ($('nhq')) return; // giữ ô tìm kiếm (và con trỏ) khi tải lại
  toolbar.innerHTML = `<input type="search" id="nhq" placeholder="Tìm nhân sự mới...">
    <span class="spacer"></span>
    <button class="btn" id="btnTpl">Mẫu checklist</button>
    ${can('review_create') ? '<button class="btn" id="btnAddRev">+ Đánh giá</button>' : ''}
    ${can('see_onboarding') ? xlsxBar('onboarding', { module: 'onboarding', importable: false }) : ''}`;
  $('nhq').oninput = (e) => { st.q = e.target.value.trim().toLowerCase(); draw(); };
  $('btnTpl').onclick = showTemplates;
  if ($('btnAddRev')) $('btnAddRev').onclick = () => openReviewForm(null);
  wireXlsx(toolbar);
}

const hit = (e) => !st.q || ['full_name', 'title', 'department'].some((k) => String(e[k] || '').toLowerCase().includes(st.q));

function obTags(e) {
  const o = e.ob;
  if (!can('see_onboarding')) return '';
  return (o.total
    ? (o.complete ? '<span class="tag ok">✓ Onboarding xong</span>' : `<span class="tag">☐ Onboarding ${o.done}/${o.total}</span>`)
    : '<span class="tag soon">☐ Chưa có checklist</span>')
    + (o.late ? `<span class="tag warn">⚠ ${o.late} quá hạn</span>` : '');
}

function cardHTML(e) {
  const o = e.ob;
  const last = e.last_review;
  const pct = o.total ? Math.round((o.done / o.total) * 100) : 0;
  const reviewTag = !can('see_reviews') ? '' : last
    ? `<span class="tag ${last.result === 'pass' ? 'ok' : ''}">${esc(last.total ?? '-')}/5 · ${esc(RESULT()[last.result] || 'chưa kết luận')}</span>`
    : '<span class="tag">chưa đánh giá</span>';
  return `<div class="panel">
    <h4>${esc(e.full_name)}</h4>
    <div class="meta">${esc([e.title, e.level, e.department, e.business_unit].filter(Boolean).join(' · '))}${e.start_date ? ' · vào ' + esc(fmtDate(e.start_date)) : ''}</div>
    ${o.total ? `<div class="bar"><i style="width:${pct}%"></i></div>` : ''}
    <div class="tags" style="margin-top:8px">
      ${obTags(e)}
      ${o.complete && e.prob_due ? `<span class="tag ${dayDiff(e.prob_due) < 0 ? 'warn' : 'soon'}">⏱ Thử việc · hạn ${esc(fmtDate(e.prob_due))}</span>` : ''}
      ${o.complete ? reviewTag : ''}
    </div>
    <div class="actions" style="justify-content:flex-start;margin-top:10px">
      ${can('see_onboarding') ? `<button class="btn sm" data-nh-ob="${esc(e.id)}">Checklist</button>` : ''}
      ${can('review_create') ? `<button class="btn sm" data-nh-rev="${esc(e.id)}">Đánh giá</button>` : ''}
      ${can('see_onboarding') ? `<button class="btn sm" data-nh-forms="${esc(e.id)}">Bài kiểm tra</button>` : ''}
      <button class="btn sm" data-nh-emp="${esc(e.id)}">Hồ sơ</button>
      ${e.can_confirm ? `<button class="btn sm primary" data-nh-ok="${esc(e.id)}">Xác nhận hoàn tất</button>` : ''}
    </div></div>`;
}

function reviewsHTML(reviews) {
  if (!can('see_reviews')) return '';
  return `<div class="nh-sec"><h2 class="sec">Lịch sử đánh giá (${reviews.length})</h2>
      ${reviews.length ? xlsxBar('probation', { module: 'probation', importable: false }) : ''}</div>
    ${reviews.length ? `<div class="tbl-wrap"><table class="grid"><thead><tr><th>Nhân sự</th><th>Ngày</th><th>Người đánh giá</th><th>Điểm</th><th>Kết luận</th><th>Xác nhận</th></tr></thead>
      <tbody>${reviews.map((r) => `<tr data-rev="${esc(r.id)}" tabindex="0">
        <td><b>${esc(r.employee_name)}</b></td><td>${esc(fmtDate(r.review_date))}</td><td>${esc(r.reviewer)}</td>
        <td>${esc(r.total ?? '-')}/5</td><td>${esc(RESULT()[r.result] || '')}</td>
        <td>${r.confirmed_at ? `<span class="tag ok" title="${esc(r.confirmed_by_name || '')}">✓ ${esc(fmtDate(r.confirmed_at))}</span>` : '<span class="meta">chưa</span>'}</td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="empty">Chưa có đánh giá nào.</div>'}`;
}

/** Phiếu kiểm tra / biểu mẫu đã nộp — gồm cả phiếu nộp ở trang /bai-kiem-tra của nhân viên đã chính thức. */
function formsHTML(rows) {
  if (!can('see_onboarding')) return '';
  const title = (code) => code.replace(/^HRD-09-/, '');
  return `<div class="nh-sec"><h2 class="sec">Phiếu kiểm tra & biểu mẫu đã nộp (${rows.length})</h2>
      <span class="meta">Link làm bài: <a href="/bai-kiem-tra" target="_blank" rel="noopener">${esc(location.origin)}/bai-kiem-tra</a></span></div>
    ${rows.length ? `<div class="tbl-wrap"><table class="grid"><thead><tr><th>Nhân sự</th><th>Biểu mẫu</th><th>Ngày nộp</th><th>Trạng thái</th><th>Điểm</th></tr></thead>
      <tbody>${rows.map((r) => `<tr data-nfrow="${esc(r.id)}" tabindex="0">
        <td><b>${esc(r.employee?.full_name || '')}</b><div class="meta">${esc(r.respondent_email || '')}</div></td>
        <td>${esc(title(r.form_code))}</td><td>${esc(fmtDate(r.created_at))}</td>
        <td><span class="tag ${r.status === 'graded' ? 'ok' : ''}">${esc(FORM_STATUS[r.status])}</span></td>
        <td>${r.score == null ? '' : esc(r.score + (/Test/.test(r.form_code) ? '%' : '/5'))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="empty">Chưa có phiếu nào được nộp.</div>'}`;
}

function drawView(view) {
  const d = st.data;
  const rows = d.employees.filter(hit);
  view.innerHTML = `
    <div class="meta" style="margin-bottom:10px">Nhân sự đã nhận offer và vào làm, còn trong thời gian thử việc. Hồ sơ ở lại nhóm này cho tới khi checklist onboarding xong và quản lý xác nhận đạt — sau đó tự chuyển sang Hồ sơ nhân sự.</div>
    ${rows.length ? `<div class="cards">${rows.map(cardHTML).join('')}</div>`
      : `<div class="empty">${d.employees.length ? 'Không có nhân sự phù hợp.' : 'Không có nhân sự mới nào đang thử việc.'}</div>`}
    ${formsHTML(st.forms || [])}
    ${reviewsHTML(d.reviews)}`;
  const byId = (id) => d.employees.find((e) => e.id === id);
  view.querySelectorAll('[data-nh-ob]').forEach((b) => { b.onclick = () => openOnboarding(byId(b.dataset.nhOb)); });
  view.querySelectorAll('[data-nh-rev]').forEach((b) => { b.onclick = () => openReviewForm(null, b.dataset.nhRev); });
  view.querySelectorAll('[data-nh-forms]').forEach((b) => { b.onclick = () => openForms(byId(b.dataset.nhForms)); });
  view.querySelectorAll('[data-nh-emp]').forEach((b) => { b.onclick = () => openProfile(byId(b.dataset.nhEmp)); });
  view.querySelectorAll('[data-nh-ok]').forEach((b) => { b.onclick = () => confirmProbation(byId(b.dataset.nhOk)); });
  view.querySelectorAll('tr[data-nfrow]').forEach((tr) => {
    const r = st.forms.find((x) => x.id === tr.dataset.nfrow);
    const open = async () => {
      const e = { id: r.employee_id, full_name: r.employee?.full_name || r.respondent_email };
      try {
        const fd = await get(`/api/employees/${e.id}/forms`);
        const full = fd.responses.find((x) => x.id === r.id);
        openFormResponse(e, fd, fd.forms.find((f) => f.code === r.form_code), full);
      } catch (err) { toast(err.message, 5000); }
    };
    tr.onclick = open;
    tr.onkeydown = (ev) => { if (ev.key === 'Enter') open(); };
  });
  view.querySelectorAll('tr[data-rev]').forEach((tr) => {
    const open = () => openReviewForm(d.reviews.find((r) => r.id === tr.dataset.rev));
    tr.onclick = open;
    tr.onkeydown = (e) => { if (e.key === 'Enter') open(); };
  });
  wireXlsx(view);
}

/* ---------- Xác nhận hoàn tất thử việc ---------- */
async function confirmProbation(e) {
  if (!e) return;
  if (!(await confirmBox('Xác nhận hoàn tất', `Xác nhận ${e.full_name} hoàn tất thử việc và chuyển sang Hồ sơ nhân sự?`, { ok: 'Xác nhận' }))) return;
  try {
    const r = await post(`/api/employees/${e.id}/probation/confirm`);
    toast(r.message || 'Đã chuyển sang Hồ sơ nhân sự');
  } catch (err) { toast(err.message, 5000); }
  st.reload();
}

/* ---------- Bài kiểm tra & biểu mẫu (HRD-09-F.01…F.04) ---------- */
const FORM_STATUS = { draft: 'Nháp', submitted: 'Đã nộp', graded: 'Đã chấm' };
const scoreText = (f, r) => (r.score == null ? ''
  : f.kind === 'test' ? `${(r.grades || []).filter((g) => g === true).length}/${f.items.length} câu đúng (${r.score}%)` : `${r.score}/5`);

async function openForms(e) {
  if (!e) return;
  let d;
  try { d = await get(`/api/employees/${e.id}/forms`); } catch (err) { return toast(err.message, 5000); }
  const link = `${location.origin}/bai-kiem-tra`;
  openDrawer('Bài kiểm tra — ' + e.full_name, `<div class="meta" style="margin-bottom:10px">Nhân viên tự làm bài, không cần đăng nhập, tại
      <a href="/bai-kiem-tra" target="_blank" rel="noopener">${esc(link)}</a> (nhập email công ty để ghi nhận phiếu).
      ${d.can.grade ? '' : 'Đáp án và chấm điểm chỉ dành cho HR Manager.'}</div>` + d.forms.map((f) => {
    const rs = d.responses.filter((r) => r.form_code === f.code);
    return `<div class="panel" style="margin-bottom:10px">
      <h4>${esc(f.title)}</h4><div class="meta">${esc(f.code)} · ${esc(f.hint)}</div>
      ${rs.map((r) => `<div class="meta" style="margin-top:6px">• <a href="#" data-nf-open="${esc(r.id)}">${esc(fmtDate(r.created_at))}</a>
        — <span class="tag ${r.status === 'graded' ? 'ok' : ''}">${esc(FORM_STATUS[r.status])}</span> ${esc(scoreText(f, r))}</div>`).join('')}
      ${d.can.fill ? `<div class="actions" style="justify-content:flex-start;margin-top:8px"><button class="btn sm" data-nf-new="${esc(f.code)}">+ Làm bài</button></div>` : ''}
    </div>`;
  }).join('') || '<div class="empty">Chưa có biểu mẫu.</div>');
  const body = $('dBody') || document;
  body.querySelectorAll('[data-nf-new]').forEach((b) => { b.onclick = () => openFormResponse(e, d, d.forms.find((f) => f.code === b.dataset.nfNew), null); });
  body.querySelectorAll('[data-nf-open]').forEach((a) => {
    a.onclick = (ev) => {
      ev.preventDefault();
      const r = d.responses.find((x) => x.id === a.dataset.nfOpen);
      openFormResponse(e, d, d.forms.find((f) => f.code === r.form_code), r);
    };
  });
}

/** Một bài làm: nhân viên / HR điền câu trả lời; người chấm thấy đáp án và đánh dấu đúng / sai. */
const AI_V = { dung: ['Đúng', 'ok'], mot_phan: ['Một phần', 'warn'], sai: ['Sai', 'bad'], bo_trong: ['Bỏ trống', 'bad'] };
const aiHTML = (x) => (x && AI_V[x.v] ? `<span class="nf-ai-v nf-ai-${AI_V[x.v][1]}">Claude: ${AI_V[x.v][0]}</span> ${esc(x.why || '')}` : '');
function aiSummary(a) {
  const n = (v) => a.items.filter((x) => x?.v === v).length;
  return `Claude gợi ý: ${n('dung')} đúng · ${n('mot_phan')} một phần · ${n('sai') + n('bo_trong')} sai/bỏ trống. ${a.summary || ''}`;
}

function openFormResponse(e, d, f, r) {
  const ans = r?.answers || [];
  const grades = r?.grades || [];
  const canAnswer = d.can.fill && (!r || r.status !== 'graded' || isHR());
  const grader = d.can.grade && !!r;
  const dis = canAnswer ? '' : ' disabled';
  const item = (it, i) => {
    const a = ans[i] || {};
    const label = it.type === 'custom' ? `Câu ${it.no} (LM1 đặt theo vai trò)` : it.no ? `Câu ${it.no}. ${it.q}` : it.q;
    const g = grades[i];
    return `<div class="field wide nf-item" data-i="${i}"><label>${esc(label)}</label>
      ${it.type === 'custom' ? `<input data-q placeholder="Câu hỏi" value="${esc(a.q || '')}"${dis}>` : ''}
      ${it.type === 'scale' ? `<select data-s${dis}><option value="">Điểm 1–5</option>${[1, 2, 3, 4, 5].map((n) => `<option ${a.s === n ? 'selected' : ''}>${n}</option>`).join('')}</select>` : ''}
      <textarea data-a rows="${f.kind === 'report' ? 3 : 2}" placeholder="${it.type === 'scale' || it.type === 'comment' ? 'Góp ý' : 'Trả lời'}"${dis}>${esc(a.a || '')}</textarea>
      ${grader && it.key ? `<div class="meta nf-key"><b>Đáp án:</b> ${esc(it.key)}</div>` : ''}
      ${grader && f.kind === 'test' ? `<div class="nf-grade"><label><input type="radio" name="g${i}" value="1" ${g === true ? 'checked' : ''}> Đúng</label>
        <label><input type="radio" name="g${i}" value="0" ${g === false ? 'checked' : ''}> Sai</label></div><div class="nf-ai" data-ai="${i}">${aiHTML(r.ai_review?.items?.[i])}</div>` : ''}
    </div>`;
  };
  const aiOn = grader && f.kind === 'test' && d.can.ai;
  openModal(`${f.title} — ${e.full_name}`, `<div class="meta">${esc(f.code)} · ${esc(f.hint)}${r ? ` · ${esc(FORM_STATUS[r.status])} ${esc(scoreText(f, r))}` : ''}</div>
    ${aiOn ? `<div class="nf-aibar"><button type="button" class="btn" id="nfAi">${r.ai_review ? 'Claude chấm lại' : 'Claude chấm thử'}</button>
      <span class="meta" id="nfAiSum">${r.ai_review ? esc(aiSummary(r.ai_review)) : 'Claude so từng câu trả lời với đáp án và gợi ý Đúng / Sai. Điểm chỉ lưu khi bạn bấm “Lưu chấm điểm”.'}</span></div>` : ''}
    <form id="fNf" novalidate>${f.items.map(item).join('')}
      ${grader ? `<div class="field wide"><label for="nfNote">Nhận xét của người chấm</label><textarea id="nfNote" rows="2">${esc(r.grader_note || '')}</textarea></div>` : ''}
      <div class="actions">
        ${r && d.can.delete ? '<button type="button" class="btn danger" id="nfDel">Xoá</button>' : ''}
        <button type="button" class="btn" id="nfClose">Đóng</button>
        ${canAnswer ? '<button type="button" class="btn" id="nfSave">Lưu nháp</button>' : ''}
        ${canAnswer && (!r || r.status === 'draft') ? '<button type="button" class="btn primary" id="nfSubmit">Nộp bài</button>' : ''}
        ${grader ? '<button type="button" class="btn primary" id="nfGrade">Lưu chấm điểm</button>' : ''}
      </div></form>`);
  const form = $('fNf');
  const read = () => [...form.querySelectorAll('.nf-item')].map((el) => ({
    a: el.querySelector('[data-a]').value, q: el.querySelector('[data-q]')?.value,
    s: el.querySelector('[data-s]')?.value ? Number(el.querySelector('[data-s]').value) : null,
  }));
  const done = async (msg) => { closeAll(); toast(msg); st.reload?.(); if (d.forms) await openForms(e); };
  const save = (btn, submit) => submitting(btn, async () => {
    try {
      const body = { answers: read(), submit };
      if (r) await patch(`/api/newhire-forms/${r.id}`, body);
      else await post(`/api/employees/${e.id}/forms`, { form_code: f.code, ...body });
      await done(submit ? 'Đã nộp bài' : 'Đã lưu nháp');
    } catch (err) { toast(err.message, 6000); }
  });
  $('nfClose').onclick = closeAll;
  if ($('nfSave')) $('nfSave').onclick = () => save($('nfSave'), false);
  if ($('nfSubmit')) $('nfSubmit').onclick = () => save($('nfSubmit'), true);
  if ($('nfGrade')) {
    $('nfGrade').onclick = () => submitting($('nfGrade'), async () => {
      const g = f.items.map((_, i) => { const c = form.querySelector(`input[name="g${i}"]:checked`); return c ? c.value === '1' : null; });
      try {
        // Người chấm cũng được sửa câu trả lời nếu là HR (làm hộ trên giấy); quản lý chỉ chấm.
        await patch(`/api/newhire-forms/${r.id}`, { ...(canAnswer ? { answers: read() } : {}), ...(f.kind === 'test' ? { grades: g } : {}), grader_note: $('nfNote').value });
        await done('Đã lưu chấm điểm');
      } catch (err) { toast(err.message, 6000); }
    });
  }
  if ($('nfAi')) {
    $('nfAi').onclick = () => submitting($('nfAi'), async () => {
      $('nfAiSum').textContent = 'Claude đang đọc bài…';
      try {
        const { data } = await post(`/api/newhire-forms/${r.id}/ai-review`, {});
        r.ai_review = data;
        data.items.forEach((x, i) => {
          const box = form.querySelector(`[data-ai="${i}"]`);
          if (box) box.innerHTML = aiHTML(x);
          // Chỉ điền sẵn câu người chấm chưa chọn; "một phần" để người chấm tự quyết.
          const pick = { dung: '1', sai: '0', bo_trong: '0' }[x?.v];
          if (pick && !form.querySelector(`input[name="g${i}"]:checked`)) form.querySelector(`input[name="g${i}"][value="${pick}"]`).checked = true;
        });
        $('nfAiSum').textContent = aiSummary(data);
        $('nfAi').textContent = 'Claude chấm lại';
      } catch (err) { $('nfAiSum').textContent = err.message; }
    });
  }
  if ($('nfDel')) {
    $('nfDel').onclick = async () => {
      if (!(await confirmBox('Xoá bài làm', `Xoá bài "${f.title}" của ${e.full_name}? Không khôi phục được.`, { ok: 'Xoá', danger: true }))) return openFormResponse(e, d, f, r);
      try { await del(`/api/newhire-forms/${r.id}`); await done('Đã xoá'); } catch (err) { toast(err.message, 6000); }
    };
  }
}

/* ---------- Hồ sơ rút gọn (hồ sơ đầy đủ ở tab Hồ sơ nhân sự) ---------- */
function openProfile(e) {
  if (!e) return;
  const row = (k, v) => (v ? `<tr><th style="width:38%">${esc(k)}</th><td>${esc(v)}</td></tr>` : '');
  openDrawer(e.full_name, `<table class="grid"><tbody>
      ${row('Mã nhân viên', e.employee_code)}${row('Chức danh', e.title)}${row('Cấp bậc', e.level)}
      ${row('Phòng ban', e.department)}${row('Ngành hàng / BU', e.business_unit)}${row('Email', e.email)}
      ${row('Ngày vào làm', fmtDate(e.start_date))}${row('Hạn thử việc', fmtDate(e.prob_due))}
    </tbody></table>
    <div class="actions"><button class="btn" id="nhPeople">Mở trong Hồ sơ nhân sự</button></div>`);
  $('nhPeople').onclick = () => { closeAll(); navigate(`/people?id=${encodeURIComponent(e.id)}`); };
}

/* ---------- Checklist onboarding ---------- */
async function openOnboarding(e) {
  if (!e) return;
  let items;
  try { items = (await get(`/api/employees/${e.id}/onboarding`)).data; } catch (err) { return toast(err.message, 5000); }
  const mine = st.data.can.my_employee_id === e.id;
  const canTick = can('onboarding_tick') && (isHR() || mine);
  const late = (i) => !i.done && i.due_date && dayDiff(i.due_date) < 0;

  openDrawer('Onboarding — ' + e.full_name, items.length ? `
    <ul class="checklist">${items.map((i) => `<li class="${i.done ? 'done' : ''}">
        <input type="checkbox" data-item="${esc(i.id)}" ${i.done ? 'checked' : ''} ${canTick ? '' : 'disabled'} aria-label="${esc(i.title)}">
        <div style="flex:1;min-width:0"><span class="t">${esc(i.title)}</span>
          <div class="meta">${esc(i.owner_role || '')}${i.due_date ? ' · hạn ' + esc(fmtDate(i.due_date)) : ''}${late(i) ? ' · <b class="nh-late">quá hạn</b>' : ''}</div></div>
        ${can('onboarding_delete') ? `<button class="btn ghost sm" data-del-item="${esc(i.id)}" title="Xoá việc này">✕</button>` : ''}
      </li>`).join('')}</ul>
    ${can('onboarding_create') ? addItemHTML() : ''}
    ${can('onboarding_delete') ? '<div class="actions" style="margin-top:14px"><button class="btn danger" id="obClear">Xoá checklist</button></div>' : ''}`
    : can('onboarding_create') ? `<p class="empty">Chưa có checklist. Chọn mẫu để tạo:</p>
       ${st.data.templates.length ? `<div class="field"><label for="obTpl">Mẫu</label><select id="obTpl">${st.data.templates.map((t) =>
         `<option value="${esc(t.id)}">${esc(t.name)} (${t.items.length} việc)</option>`).join('')}</select></div>
       <div class="field"><label for="obStart">Mốc ngày bắt đầu</label><input type="date" id="obStart" value="${esc(e.start_date || today())}"></div>
       <div class="actions"><button class="btn primary" id="obApply">Áp dụng mẫu</button></div>`
         : '<p class="meta">Chưa có mẫu checklist nào. Tạo mẫu ở nút "Mẫu checklist".</p>'}`
    : '<p class="empty">Chưa có checklist.</p>');

  const again = () => { st.reload(); openOnboarding(e); };
  document.querySelectorAll('[data-item]').forEach((cb) => {
    cb.onchange = async () => {
      cb.disabled = true;
      try {
        await patch(`/api/onboarding-items/${cb.dataset.item}`, { done: cb.checked });
        again();
      } catch (err) { cb.checked = !cb.checked; cb.disabled = false; toast(err.message, 6000); }
    };
  });
  document.querySelectorAll('[data-del-item]').forEach((b) => {
    b.onclick = () => submitting(b, async () => {
      try { await del(`/api/onboarding-items/${b.dataset.delItem}`); again(); } catch (err) { toast(err.message, 6000); }
    });
  });
  if ($('obAddForm')) {
    $('obAddForm').onsubmit = (ev) => {
      ev.preventDefault();
      submitting($('obAddBtn'), async () => {
        try {
          await post(`/api/employees/${e.id}/onboarding`, readFields(ADD_SPEC, 'ob', $('obAddForm')));
          toast('Đã thêm việc');
          again();
        } catch (err) { showFieldErrors($('obAddForm'), err, 'ob_'); if (!Object.keys(err.errors).length) toast(err.message, 6000); }
      });
    };
  }
  if ($('obApply')) {
    $('obApply').onclick = () => submitting($('obApply'), async () => {
      try {
        const r = await post(`/api/employees/${e.id}/onboarding/apply`, { template_id: $('obTpl').value, start_date: $('obStart').value || null });
        toast(r.message || 'Đã tạo checklist');
        again();
      } catch (err) { toast(err.message, 6000); }
    });
  }
  if ($('obClear')) {
    $('obClear').onclick = async () => {
      if (!(await confirmBox('Xoá checklist', `Xoá toàn bộ checklist của ${e.full_name}?`, { ok: 'Xoá', danger: true }))) return openOnboarding(e);
      try { await del(`/api/employees/${e.id}/onboarding`); toast('Đã xoá checklist'); again(); } catch (err) { toast(err.message, 6000); }
    };
  }
}

const ADD_SPEC = [
  { k: 'title', label: 'Việc cần làm *', wide: true },
  { k: 'owner_role', label: 'Phụ trách', hint: 'HR, IT, Manager…' },
  { k: 'due_date', label: 'Hạn', type: 'date' },
];

const addItemHTML = () => `<form id="obAddForm" class="nh-add" novalidate>
  <h4>Thêm việc</h4><div class="row2">${fieldsHTML(ADD_SPEC, {}, 'ob')}</div>
  <div class="actions"><button class="btn" id="obAddBtn">+ Thêm việc</button></div></form>`;

/* ---------- Mẫu checklist ---------- */
function showTemplates() {
  const tpls = st.data.templates;
  const off = (n) => `ngày ${n >= 0 ? '+' : ''}${n}`;
  openModal('Mẫu onboarding', `
    ${tpls.length ? tpls.map((t) => `<div class="panel" style="margin-bottom:10px">
      <div class="nh-tpl-head"><h4>${esc(t.name)}${t.department ? ` <span class="meta">· ${esc(t.department)}</span>` : ''}</h4>
        <span class="spacer"></span>
        ${can('onboarding_edit') ? `<button class="btn sm" data-tpl-edit="${esc(t.id)}">Sửa</button>` : ''}
        ${can('onboarding_delete') ? `<button class="btn sm danger" data-tpl-del="${esc(t.id)}">Xoá</button>` : ''}</div>
      <ol class="meta" style="margin:6px 0 0;padding-left:18px">${t.items.map((i) =>
        `<li>${esc(i.title)} — ${esc(i.owner_role || '')} (${off(i.day_offset)})</li>`).join('') || '<li>Chưa có việc nào</li>'}</ol></div>`).join('')
      : '<p class="empty">Chưa có mẫu nào.</p>'}
    <div class="actions">${can('onboarding_create') ? '<button class="btn" id="tNew">+ Mẫu mới</button>' : ''}<button class="btn" id="tClose">Đóng</button></div>`);
  $('tClose').onclick = closeAll;
  if ($('tNew')) $('tNew').onclick = () => editTemplate(null);
  document.querySelectorAll('[data-tpl-edit]').forEach((b) => { b.onclick = () => editTemplate(tpls.find((t) => t.id === b.dataset.tplEdit)); });
  document.querySelectorAll('[data-tpl-del]').forEach((b) => {
    b.onclick = async () => {
      const t = tpls.find((x) => x.id === b.dataset.tplDel);
      if (!(await confirmBox('Xoá mẫu', `Xoá mẫu "${t.name}"? Checklist đã áp cho nhân sự vẫn giữ nguyên.`, { ok: 'Xoá', danger: true }))) return showTemplates();
      try { await del(`/api/onboarding-templates/${t.id}`); toast('Đã xoá mẫu'); await st.reload(); showTemplates(); } catch (err) { toast(err.message, 6000); }
    };
  });
}

function itemRowHTML(i = {}) {
  return `<tr class="nh-it">
    <td><input data-k="title" value="${esc(i.title || '')}" placeholder="Việc cần làm" aria-label="Việc cần làm"></td>
    <td><input data-k="owner_role" value="${esc(i.owner_role || '')}" placeholder="HR, IT…" list="nhOwners" aria-label="Phụ trách"></td>
    <td><input data-k="day_offset" type="number" step="1" value="${esc(i.day_offset ?? 0)}" aria-label="Số ngày so với ngày bắt đầu"></td>
    <td class="nh-it-btns"><button type="button" class="btn ghost sm" data-mv="-1" title="Lên">↑</button><button type="button" class="btn ghost sm" data-mv="1" title="Xuống">↓</button><button type="button" class="btn ghost sm" data-rm title="Bỏ việc này">✕</button></td></tr>`;
}

function editTemplate(t) {
  const owners = [...new Set(['HR', 'IT', 'Manager', ...st.data.templates.flatMap((x) => x.items.map((i) => i.owner_role)).filter(Boolean)])];
  openModal(t ? 'Sửa mẫu onboarding' : 'Mẫu onboarding mới', `<form id="fTpl" novalidate>
    <div class="row2">${fieldsHTML([{ k: 'name', label: 'Tên mẫu *' }, { k: 'department', label: 'Phòng ban (nếu riêng)' }], t || {}, 'm')}</div>
    <div class="meta" style="margin-bottom:6px">Ngày: số ngày so với mốc bắt đầu (âm = trước ngày vào làm). Hạn mỗi việc = mốc + số ngày.</div>
    <div class="tbl-wrap"><table class="grid nh-items"><thead><tr><th>Việc cần làm</th><th style="width:22%">Phụ trách</th><th style="width:13%">Ngày</th><th style="width:96px"></th></tr></thead>
      <tbody id="tplRows">${(t?.items || []).map(itemRowHTML).join('') || itemRowHTML()}</tbody></table></div>
    <datalist id="nhOwners">${owners.map((o) => `<option value="${esc(o)}">`).join('')}</datalist>
    <div class="err-box" id="tplErr"></div>
    <div class="actions"><button type="button" class="btn" id="tAdd">+ Thêm việc</button><span class="spacer"></span>
      <button type="button" class="btn" id="tBack">Quay lại</button><button class="btn primary" id="tSave">Lưu</button></div></form>`);
  const body = $('tplRows');
  body.onclick = (ev) => {
    const b = ev.target.closest('button');
    if (!b) return;
    const tr = b.closest('tr');
    if (b.dataset.rm !== undefined) tr.remove();
    else if (b.dataset.mv === '-1' && tr.previousElementSibling) tr.parentNode.insertBefore(tr, tr.previousElementSibling);
    else if (b.dataset.mv === '1' && tr.nextElementSibling) tr.parentNode.insertBefore(tr.nextElementSibling, tr);
  };
  $('tAdd').onclick = () => { body.insertAdjacentHTML('beforeend', itemRowHTML()); body.lastElementChild.querySelector('input').focus(); };
  $('tBack').onclick = showTemplates;
  $('fTpl').onsubmit = (ev) => {
    ev.preventDefault();
    const rows = [...body.querySelectorAll('tr')];
    const items = rows.map((tr, i) => {
      const v = (k) => tr.querySelector(`[data-k="${k}"]`).value.trim();
      return { title: v('title') || null, owner_role: v('owner_role') || null, day_offset: v('day_offset') === '' ? 0 : Number(v('day_offset')), sort_order: i + 1 };
    }).filter((i) => i.title || i.owner_role);
    const payload = { ...readFields([{ k: 'name' }, { k: 'department' }], 'm', $('fTpl')), items };
    submitting($('tSave'), async () => {
      try {
        if (t) await patch(`/api/onboarding-templates/${t.id}`, payload);
        else await post('/api/onboarding-templates', payload);
        toast('Đã lưu mẫu');
        await st.reload();
        showTemplates();
      } catch (err) {
        showFieldErrors($('fTpl'), err, 'm_');
        const itemErr = Object.entries(err.errors).filter(([k]) => k.startsWith('items.'))
          .map(([k, m]) => `Dòng ${Number(k.split('.')[1]) + 1}: ${m[0]}`);
        $('tplErr').innerHTML = itemErr.map((m) => `<div class="err-text">${esc(m)}</div>`).join('');
        if (!Object.keys(err.errors).length) toast(err.message, 6000);
      }
    });
  };
}

/* ---------- Đánh giá thử việc ---------- */
async function employeeOptions() {
  if (!st.empOptions) st.empOptions = (await get('/api/employee-options')).data;
  return st.empOptions;
}

function reviewSpec(emps) {
  return [
    { k: 'employee_id', label: 'Nhân sự *', type: 'select', opts: [['', '— chọn —'], ...emps.map((e) => [e.id, e.full_name])] },
    { k: 'review_date', label: 'Ngày đánh giá', type: 'date' },
    { k: 'reviewer', label: 'Người đánh giá' },
    { k: 'result', label: 'Kết luận', type: 'select', opts: [['', '— chưa kết luận —'], ...Object.entries(RESULT())] },
    ...CRITERIA().map(([k, l]) => ({ k: 's_' + k, label: l + ' (1-5)', type: 'number', step: '1' })),
    { k: 'strengths', label: 'Điểm mạnh', type: 'textarea', wide: true, rows: 3 },
    { k: 'improvements', label: 'Cần cải thiện', type: 'textarea', wide: true, rows: 3 },
    { k: 'note', label: 'Ghi chú khác', type: 'textarea', wide: true, rows: 2 },
  ];
}

async function openReviewForm(r, empId) {
  let emps;
  try { emps = await employeeOptions(); } catch (err) { return toast(err.message, 5000); }
  // Nhân sự của đánh giá cũ có thể không còn trong danh sách chọn (vd đã nghỉ): vẫn giữ để không mất liên kết.
  if (r && !emps.some((e) => e.id === r.employee_id)) emps = [...emps, { id: r.employee_id, full_name: r.employee_name || r.employee_id }];
  const spec = reviewSpec(emps);
  const editable = r ? can('review_edit') : can('review_create');
  const values = r
    ? { ...r, ...Object.fromEntries(CRITERIA().map(([k]) => ['s_' + k, r.scores?.[k] ?? ''])) }
    : { employee_id: empId || '', review_date: today() };
  openModal(r ? (editable ? 'Sửa đánh giá thử việc' : 'Đánh giá thử việc') : 'Đánh giá thử việc', `<form id="fRev" novalidate>
    <div class="row2">${fieldsHTML(spec, values, 'm')}</div>
    ${r?.confirmed_at ? `<p class="meta">Đã xác nhận hoàn tất ngày ${esc(fmtDate(r.confirmed_at))}${r.confirmed_by_name ? ' bởi ' + esc(r.confirmed_by_name) : ''}.</p>` : ''}
    <div class="actions">
      ${r && can('review_delete') ? '<button type="button" class="btn danger" id="rDel">Xoá đánh giá</button><span class="spacer"></span>' : ''}
      <button type="button" class="btn" id="rCancel">${editable ? 'Huỷ' : 'Đóng'}</button>
      ${editable ? '<button class="btn primary" id="rSave">Lưu</button>' : ''}</div></form>`);
  const form = $('fRev');
  if (!editable) form.querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });
  $('rCancel').onclick = closeAll;
  form.onsubmit = (ev) => {
    ev.preventDefault();
    if (!editable) return;
    const o = readFields(spec, 'm', form);
    if (!o.employee_id) { toast('Chọn nhân sự'); return; }
    const scores = {};
    for (const [k] of CRITERIA()) {
      if (o['s_' + k] != null) scores[k] = o['s_' + k];
      delete o['s_' + k];
    }
    submitting($('rSave'), async () => {
      try {
        if (r) await patch(`/api/probation-reviews/${r.id}`, { ...o, scores });
        else await post('/api/probation-reviews', { ...o, scores });
        closeAll();
        toast('Đã lưu đánh giá');
        st.reload();
      } catch (err) {
        // Lỗi "scores.chuyen_mon" → ô s_chuyen_mon
        const errors = Object.fromEntries(Object.entries(err.errors).map(([k, m]) => [k.replace(/^scores\./, 's_'), m]));
        showFieldErrors(form, { errors }, 'm_');
        if (!Object.keys(errors).length || errors.scores) toast(errors.scores?.[0] || err.message, 6000);
      }
    });
  };
  if ($('rDel')) {
    $('rDel').onclick = async () => {
      if (!(await confirmBox('Xoá đánh giá', 'Xoá đánh giá này? Không khôi phục được.', { ok: 'Xoá', danger: true }))) return;
      try { await del(`/api/probation-reviews/${r.id}`); toast('Đã xoá'); st.reload(); } catch (err) { toast(err.message, 6000); }
    };
  }
}
