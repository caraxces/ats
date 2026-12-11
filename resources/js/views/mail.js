/*
 * Thư & Email — chuyển từ viewMail/offerForm/openOffer/composeEmail/templateList/printLetter của app cũ
 * (index.html:1407-1775). Điền biến vào mẫu do máy chủ làm (App\Services\MailTemplates), để thư xem trước,
 * thư in và thư gửi đi luôn giống nhau.
 */
import { del, get, patch, post } from '../core/api.js';
import { addDays, dayDiff, today } from '../core/dates.js';
import { $, closeAll, confirmBox, esc, fmtDate, fmtDateTime, openDrawer, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { fieldsHTML, readFields } from '../core/forms.js';
import { printDoc, todayVN } from '../core/print.js';
import { isHR, perm, session } from '../core/session.js';

export const READY = true;

export const OFFER_STATUS = { draft: 'Nháp', sent: 'Đã gửi', accepted: 'Đồng ý', declined: 'Từ chối', expired: 'Hết hạn' };
const MAIL_STATUS = { draft: 'Nháp', opened_in_gmail: 'Đã mở Gmail', sent: 'Đã gửi', failed: 'Lỗi' };
const CHANNEL = { gmail: 'Gmail', gmail_api: 'Gmail API', smtp: 'Máy chủ', resend: 'Resend (app cũ)' };
const WORK_TIME = 'Thứ 2 - Thứ 6, 8h30 - 17h30';
/** Như kiểm tra của app cũ (và của máy chủ). */
const EMAIL_RE = /^[^@\s]+@[^@\s.]+\.[^@\s]+$/;

export const OFFER_SPEC = () => [
  { k: 'candidate_name', label: 'Tên ứng viên *' },
  { k: 'candidate_email', label: 'Email ứng viên' },
  { k: 'position_title', label: 'Vị trí *' },
  { k: 'department', label: 'Phòng ban' },
  { k: 'salary_gross', label: 'Lương chính thức (gross, VNĐ)', type: 'number' },
  { k: 'allowance', label: 'Phụ cấp' },
  { k: 'start_date', label: 'Ngày bắt đầu', type: 'date' },
  { k: 'probation_months', label: 'Thử việc (tháng)', type: 'number', step: '0.5' },
  { k: 'probation_salary_pct', label: 'Lương thử việc (%)', type: 'number' },
  { k: 'work_location', label: 'Nơi làm việc' },
  { k: 'work_time', label: 'Thời gian làm việc' },
  { k: 'manager_name', label: 'Quản lý trực tiếp' },
  { k: 'signer_name', label: 'Người ký' },
  { k: 'signer_title', label: 'Chức vụ người ký' },
  { k: 'expires_on', label: 'Hạn phản hồi', type: 'date' },
  { k: 'status', label: 'Trạng thái', type: 'select', opts: [['draft', 'Nháp'], ['sent', 'Đã gửi'], ['accepted', 'Ứng viên đồng ý'], ['declined', 'Ứng viên từ chối'], ['expired', 'Hết hạn']] },
  { k: 'note', label: 'Ghi chú nội bộ', type: 'textarea', wide: true, rows: 2 },
];

const money = (n) => (n == null || n === '' ? '' : Number(n).toLocaleString('vi-VN'));
const firstError = (err) => Object.values(err?.errors || {})[0]?.[0] || err.message;

/** Chặn trước ở giao diện như guard() của app cũ — máy chủ vẫn kiểm lại. HR = phạm vi RLS is_hr() cũ. */
const ACTION_LABEL = { view: 'xem', create: 'tạo mới', edit: 'sửa', delete: 'xoá' };
const MODULE_LABEL = { offers: 'Offer letter', mail: 'Thư & Email' };
function guard(module, action) {
  if (perm(module, action) && isHR()) return true;
  toast(perm(module, action)
    ? `Chỉ HR / Quản trị làm được việc này ở nhóm "${MODULE_LABEL[module]}"`
    : `Vai trò "${session.role?.label || ''}" không có quyền ${ACTION_LABEL[action]} ở nhóm "${MODULE_LABEL[module]}"`, 5000);
  return false;
}

/* =================== TAB THƯ & EMAIL =================== */
const st = { offers: [], emails: [], offerErr: '', mailErr: '', restricted: false, q: '', reload: null };

export async function renderMail(view, toolbar, ctx = {}) {
  st.q = '';
  toolbar.innerHTML = `<input type="search" id="mq" placeholder="Tìm theo tên ứng viên, email...">
    <span class="spacer"></span>
    <button class="btn" id="btnTpl">Mẫu thư</button>
    ${perm('offers', 'create') && isHR() ? '<button class="btn primary" id="btnNewOffer">+ Offer</button>' : ''}`;
  $('mq').oninput = (e) => { st.q = e.target.value.trim().toLowerCase(); draw(view); };
  $('btnTpl').onclick = templateList;
  if ($('btnNewOffer')) $('btnNewOffer').onclick = () => offerForm(null, null);

  st.reload = async () => {
    const [o, m] = await Promise.all([
      get('/api/offers').catch((e) => ({ data: [], error: e })),
      get('/api/email-log').catch((e) => ({ data: [], error: e })),
    ]);
    Object.assign(st, {
      offers: o.data, emails: m.data, offerErr: o.error?.message || '', mailErr: m.error?.message || '',
      restricted: !!(o.restricted || m.restricted),
    });
    if (view.isConnected) draw(view);
  };
  view.innerHTML = '<p class="empty">Đang tải...</p>';
  await st.reload();
  if (ctx.params?.offer) openOffer(ctx.params.offer);
}

const hit = (row, keys) => !st.q || keys.some((k) => String(row[k] || '').toLowerCase().includes(st.q));

function draw(view) {
  const offers = st.offers.filter((o) => hit(o, ['candidate_name', 'position_title', 'candidate_email']));
  const mails = st.emails.filter((m) => hit(m, ['to_email', 'subject']));
  view.innerHTML = `
    ${st.restricted ? `<div class="panel mail-warn"><b>Offer letter và lịch sử email chỉ HR / Quản trị xem được.</b>
      <span class="meta">Bạn vẫn soạn được email từ hồ sơ ứng viên (mở Gmail soạn sẵn).</span></div>` : ''}
    <h2 class="sec">Offer letter (${offers.length})</h2>
    ${st.offerErr ? `<div class="empty">${esc(st.offerErr)}</div>` : offers.length ? `<table class="grid"><thead><tr><th>Ứng viên</th><th>Vị trí</th><th>Lương</th><th>Bắt đầu</th><th>Hạn phản hồi</th><th>Trạng thái</th></tr></thead>
      <tbody>${offers.map((o) => `<tr data-offer="${esc(o.id)}" tabindex="0">
        <td><b>${esc(o.candidate_name)}</b><div class="meta">${esc(o.candidate_email)}</div></td>
        <td>${esc(o.position_title)}</td><td>${esc(money(o.salary_gross))}</td>
        <td>${esc(fmtDate(o.start_date))}</td>
        <td>${o.expires_on ? `<span class="tag ${dayDiff(o.expires_on) < 0 && o.status === 'sent' ? 'warn' : ''}">${esc(fmtDate(o.expires_on))}</span>` : ''}</td>
        <td>${esc(OFFER_STATUS[o.status] || o.status)}</td></tr>`).join('')}</tbody></table>`
      : `<div class="empty">${st.offers.length ? 'Không có offer phù hợp.' : 'Chưa có offer nào. Mở hồ sơ ứng viên → "Tạo offer", hoặc bấm "+ Offer".'}</div>`}
    <h2 class="sec" style="margin-top:22px">Lịch sử email (${mails.length})</h2>
    ${st.mailErr ? `<div class="empty">${esc(st.mailErr)}</div>` : mails.length ? `<table class="grid"><thead><tr><th>Thời gian</th><th>Người nhận</th><th>Tiêu đề</th><th>Kênh</th><th>Trạng thái</th></tr></thead>
      <tbody>${mails.map((m) => `<tr data-mail="${esc(m.id)}" tabindex="0"><td>${esc(fmtDateTime(m.created_at))}</td>
        <td>${esc(m.to_email)}${m.cc_email ? `<div class="meta">CC: ${esc(m.cc_email)}</div>` : ''}</td><td>${esc(m.subject)}</td>
        <td>${esc(CHANNEL[m.channel] || m.channel)}</td>
        <td><span class="tag ${m.status === 'failed' ? 'warn' : m.status === 'sent' ? 'ok' : ''}">${esc(MAIL_STATUS[m.status] || m.status)}</span></td></tr>`).join('')}</tbody></table>`
      : `<div class="empty">${st.emails.length ? 'Không có email phù hợp.' : 'Chưa gửi email nào từ app.'}</div>`}`;
  const onRow = (sel, fn) => view.querySelectorAll(sel).forEach((tr) => {
    tr.onclick = () => fn(tr);
    tr.onkeydown = (e) => { if (e.key === 'Enter') fn(tr); };
  });
  onRow('[data-offer]', (tr) => openOffer(tr.dataset.offer));
  onRow('[data-mail]', (tr) => openMailLog(tr.dataset.mail));
}

async function openMailLog(id) {
  openModal('Email đã soạn', '<p class="empty">Đang tải...</p>');
  try {
    const m = (await get(`/api/email-log/${id}`)).data;
    $('mBody').innerHTML = `<div class="meta">${esc(fmtDateTime(m.created_at))} · ${esc(m.to_email)}${m.cc_email ? ' · CC ' + esc(m.cc_email) : ''}
        · ${esc(CHANNEL[m.channel] || m.channel)} · ${esc(MAIL_STATUS[m.status] || m.status)}${m.author?.name ? ' · ' + esc(m.author.name) : ''}</div>
      ${m.error ? `<div class="panel mail-warn" style="margin-top:8px"><b>Lỗi gửi:</b> <span class="meta">${esc(m.error)}</span></div>` : ''}
      <h4>${esc(m.subject)}</h4><div class="panel mail-body">${esc(m.body)}</div>
      <div class="actions"><button type="button" class="btn" id="mlClose">Đóng</button></div>`;
    $('mlClose').onclick = closeAll;
  } catch (err) { closeAll(); toast(err.message, 6000); }
}

/* =================== OFFER =================== */

/**
 * Form tạo / sửa offer. cand = ứng viên (giá trị đang hiện trên form của drawer, kể cả chưa lưu) khi bấm "Tạo offer".
 * Mặc định như app cũ: bắt đầu sau 14 ngày, hạn phản hồi 7 ngày, thử việc 2 tháng 85%.
 */
export async function offerForm(id, cand = null) {
  if (!guard('offers', id ? 'edit' : 'create')) return;
  let values;
  if (id) {
    try { values = (await get(`/api/offers/${id}`)).data; } catch (err) { return toast(err.message, 6000); }
  } else {
    let job = null;
    if (cand?.job_id) {
      try { job = (await get(`/api/jobs/${cand.job_id}`)).data; } catch { job = cand.job || null; }
    }
    values = {
      candidate_id: cand?.id || null, job_id: cand?.job_id || null,
      candidate_name: cand?.full_name || '', candidate_email: cand?.email || '',
      position_title: job?.title || cand?.current_title || '', department: job?.department || '',
      salary_gross: null, start_date: addDays(today(), 14), probation_months: 2, probation_salary_pct: 85,
      work_location: job?.location || 'TP. Hồ Chí Minh', work_time: WORK_TIME,
      manager_name: job?.hiring_manager || '', signer_name: '', signer_title: 'Giám đốc',
      expires_on: addDays(today(), 7), status: 'draft',
    };
  }
  const spec = OFFER_SPEC();
  openModal(id ? 'Sửa offer' : 'Tạo offer letter', `<form id="fOffer" novalidate><div class="row2">${fieldsHTML(spec, values, 'm')}</div>
    <div class="actions"><button type="button" class="btn" id="ofCancel">Huỷ</button><button class="btn primary" id="ofSave">Lưu</button></div></form>`);
  $('ofCancel').onclick = closeAll;
  $('fOffer').onsubmit = (e) => {
    e.preventDefault();
    submitting($('ofSave'), async () => {
      const raw = readFields(spec, 'm', $('fOffer'));
      if (!raw.candidate_name || !raw.position_title) return toast('Cần tên ứng viên và vị trí');
      try {
        const r = id ? await patch(`/api/offers/${id}`, raw)
          : await post('/api/offers', { ...raw, candidate_id: values.candidate_id, job_id: values.job_id });
        closeAll();
        toast(id ? 'Đã lưu offer' : 'Đã tạo offer');
        st.reload?.();
        openOffer(r.data.id);
      } catch (err) {
        showFieldErrors($('fOffer'), err, 'm_');
        if (!Object.keys(err.errors).length) toast('Lỗi lưu offer: ' + err.message, 6000);
      }
    });
  };
}

/** Drawer offer: thẻ trạng thái, cảnh báo thiếu / tự điền, thư xem trước, các nút, email đã soạn. */
export async function openOffer(id) {
  openDrawer('Offer', '<p class="empty">Đang tải...</p>');
  let res;
  try { res = await get(`/api/offers/${id}`); } catch (err) { toast(err.message, 6000); return closeAll(); }
  const o = res.data;
  const L = res.letter;
  $('dName').textContent = 'Offer — ' + o.candidate_name;
  $('dBody').innerHTML = `
    <div class="tags" style="margin-bottom:10px">
      <span class="tag ${o.status === 'accepted' ? 'ok' : o.status === 'declined' ? 'warn' : 'soon'}">${esc(OFFER_STATUS[o.status] || o.status)}</span>
      ${o.salary_gross ? `<span class="tag">${esc(money(o.salary_gross))}đ</span>` : ''}
      ${o.start_date ? `<span class="tag">bắt đầu ${esc(fmtDate(o.start_date))}</span>` : ''}
      ${o.expires_on ? `<span class="tag ${dayDiff(o.expires_on) < 0 ? 'warn' : ''}">hạn ${esc(fmtDate(o.expires_on))}</span>` : ''}
      ${o.sent_at ? `<span class="tag">gửi ${esc(fmtDateTime(o.sent_at))}</span>` : ''}
    </div>
    ${!L.template ? `<div class="panel mail-warn"><b>Chưa có mẫu thư "offer_letter".</b>
      <span class="meta">Vào "Mẫu thư" trên tab Thư & Email để tạo mẫu có mã offer_letter.</span></div>` : ''}
    ${L.missing.length ? `<div class="panel mail-warn"><b>Còn thiếu thông tin:</b> <span class="meta">${esc(L.missing.join(', '))}</span> — các chỗ này hiện dấu "…" trong thư.</div>` : ''}
    ${L.defaulted.length ? `<div class="panel mail-warn"><b>Thư đang dùng giá trị mặc định:</b> <span class="meta">${esc(L.defaulted.join('; '))}</span>
      — offer này để trống nên thư tự điền. Bấm "Sửa" để ghi đúng con số đã thoả thuận.</div>` : ''}
    ${o.note ? `<div class="meta" style="margin-bottom:10px"><b>Ghi chú nội bộ:</b> ${esc(o.note)}</div>` : ''}
    <div class="panel mail-letter">${esc(L.text)}</div>
    <div class="actions" style="margin-top:12px">
      ${perm('offers', 'delete') ? '<button type="button" class="btn danger" id="oDel">Xoá</button>' : ''}
      ${perm('offers', 'edit') ? '<button type="button" class="btn" id="oEdit">Sửa</button>' : ''}
      <button type="button" class="btn" id="oPdf">In / Lưu PDF</button>
      ${perm('mail', 'create') ? '<button type="button" class="btn primary" id="oMail">Gửi email</button>' : ''}
    </div>
    <h4 style="margin:18px 0 8px">Email đã soạn (${res.emails.length})</h4>
    ${res.emails.map((m) => `<div class="meta">• ${esc(fmtDateTime(m.created_at))} → ${esc(m.to_email)} · ${esc(CHANNEL[m.channel] || m.channel)} · ${esc(MAIL_STATUS[m.status] || m.status)}${m.error ? ' — ' + esc(m.error) : ''}</div>`).join('')
      || '<div class="empty">Chưa gửi lần nào</div>'}`;
  if ($('oEdit')) $('oEdit').onclick = () => offerForm(id);
  if ($('oDel')) {
    $('oDel').onclick = async () => {
      if (!(await confirmBox('Xoá offer', `Xoá offer của ${o.candidate_name}? Không khôi phục được. Lịch sử email vẫn được giữ.`, { ok: 'Xoá', danger: true }))) return;
      try { await del(`/api/offers/${id}`); toast('Đã xoá'); st.reload?.(); } catch (err) { toast(err.message, 6000); }
    };
  }
  $('oPdf').onclick = () => printLetter(o, L.text);
  if ($('oMail')) $('oMail').onclick = () => composeEmail({ offer: o, templateKey: 'offer_letter' });
}

/** In thư mời nhận việc theo chuẩn văn bản HD (printLetter của app cũ). */
export function printLetter(o, text) {
  printDoc({
    docName: 'Thư mời nhận việc / Job Offer — ' + (o.position_title || ''),
    docNo: 'JO……………………/HD-HRD',
    title: 'Thư mời nhận việc  I  Job Offer',
    subtitle: o.candidate_name || '',
    meta: `HeliDirect LLC.  |  TP. Hồ Chí Minh, ngày ${todayVN()}  |  Tài liệu nội bộ`,
    bodyHTML: `<pre class="hd-body">${esc(text)}</pre>`,
  });
}

/* =================== SOẠN & GỬI EMAIL =================== */
let mailStatus = null; // probe kênh máy chủ, nạp một lần mỗi lần tải trang (như state.resend cũ)
async function probeServer() {
  if (mailStatus !== null) return mailStatus;
  try {
    const r = await get('/api/mail/status');
    mailStatus = r.configured ? r : false;
  } catch { mailStatus = false; }
  return mailStatus;
}

/**
 * Chọn người nhận thư (Ứng viên / Nhân sự / Offer) trước khi soạn email.
 */
export async function pickRecipient({ templateKey = null, onSelect = null, onCancel = null } = {}) {
  openModal('Chọn người nhận', '<p class="empty">Đang tải...</p>');

  const candReq = get('/api/candidates').catch(() => ({ data: [] }));
  const empReq = get('/api/employees').catch(() => ({ data: [] }));
  const offerReq = templateKey === 'offer_letter' ? get('/api/offers').catch(() => ({ data: [] })) : Promise.resolve({ data: [] });

  const [candRes, empRes, offerRes] = await Promise.all([candReq, empReq, offerReq]);

  // Giữ cả ứng viên đã loại / tự rút: thư cảm ơn / từ chối gửi chính cho họ.
  const CAND_STATUS = { rejected: 'đã loại', withdrawn: 'tự rút' };
  const candItems = (candRes.data || [])
    .map((c) => ({
      type: 'candidate',
      groupLabel: 'Ứng viên',
      id: c.id,
      name: c.full_name,
      email: c.email || '',
      title: [c.current_title || c.job?.title || '', CAND_STATUS[c.status] || ''].filter(Boolean).join(' · '),
      raw: c,
    }));

  const empItems = (empRes.data || [])
    .filter((e) => e.status !== 'left')
    .map((e) => ({
      type: 'employee',
      groupLabel: 'Nhân sự',
      id: e.id,
      name: e.full_name,
      email: e.email || '',
      title: e.title || '',
      raw: e,
    }));

  const offerItems = (offerRes.data || []).map((o) => ({
    type: 'offer',
    groupLabel: 'Offer',
    id: o.id,
    name: o.candidate_name,
    email: o.candidate_email || '',
    title: o.position_title || '',
    raw: o,
  }));

  const tKey = String(templateKey || '').toLowerCase();
  const getGroupOrder = (type) => {
    if (tKey.includes('probation') || tKey.includes('thu_viec') || tKey.includes('employee') || tKey.includes('nhan_su')) {
      return type === 'employee' ? 0 : type === 'candidate' ? 1 : 2;
    }
    if (tKey === 'offer_letter' || tKey.includes('offer')) {
      return type === 'offer' ? 0 : type === 'candidate' ? 1 : 2;
    }
    return type === 'candidate' ? 0 : type === 'employee' ? 1 : 2;
  };

  const allItems = [...candItems, ...empItems, ...offerItems].sort((a, b) => {
    const diff = getGroupOrder(a.type) - getGroupOrder(b.type);
    if (diff !== 0) return diff;
    return (a.name || '').localeCompare(b.name || '', 'vi');
  });

  const fold = (s) => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase();

  openModal('Chọn người nhận', `
    <div class="mail-pick" id="pkWrap">
      <input type="search" class="mail-pick-search" id="pkSearch" placeholder="Tìm theo tên, email, vị trí..." autocomplete="off">
      <div class="mail-pick-list" id="pkList"></div>
      <div class="actions">
        <button type="button" class="btn" id="pkClose">Đóng</button>
      </div>
    </div>`);

  const listEl = $('pkList');
  const searchEl = $('pkSearch');
  const closeBtn = $('pkClose');
  const wrapEl = $('pkWrap');

  if (!listEl || !searchEl || !closeBtn) return;

  closeBtn.onclick = () => {
    if (onCancel) onCancel();
    else closeAll();
  };

  let currentMatches = allItems;
  let activeIndex = currentMatches.length > 0 ? 0 : -1;

  const choose = (item) => {
    if (onSelect) {
      onSelect(item);
    } else if (item.type === 'candidate') {
      composeEmail({
        candidate: {
          id: item.raw.id,
          full_name: item.raw.full_name || '',
          email: item.raw.email || '',
          current_title: item.raw.current_title || item.raw.job?.title || '',
          job_id: item.raw.job_id || null,
        },
        templateKey,
      });
    } else {
      composeEmail({ [item.type]: item.raw, templateKey });
    }
  };

  const updateActive = () => {
    const items = listEl.querySelectorAll('.mail-pick-item');
    items.forEach((el, idx) => el.classList.toggle('active', idx === activeIndex));
    const activeEl = items[activeIndex];
    if (activeEl) activeEl.scrollIntoView({ block: 'nearest' });
  };

  const renderList = () => {
    if (!currentMatches.length) {
      listEl.innerHTML = '<div class="empty">Không tìm thấy người nhận phù hợp.</div>';
      return;
    }
    listEl.innerHTML = currentMatches.map((item, idx) => `
      <div class="mail-pick-item ${idx === activeIndex ? 'active' : ''}" data-idx="${idx}">
        <div class="mail-pick-main">
          <div class="mail-pick-name">${esc(item.name || '—')}</div>
          <div class="mail-pick-meta">
            ${item.email ? `<span>${esc(item.email)}</span>` : '<span class="mail-pick-noemail">Chưa có email</span>'}
            ${item.title ? `<span>${esc(item.title)}</span>` : ''}
          </div>
        </div>
        <span class="mail-pick-badge mail-pick-badge-${esc(item.type)}">${esc(item.groupLabel)}</span>
      </div>`).join('');

    listEl.querySelectorAll('.mail-pick-item').forEach((el) => {
      el.onclick = () => {
        const idx = Number(el.dataset.idx);
        if (currentMatches[idx]) choose(currentMatches[idx]);
      };
    });

    const activeEl = listEl.querySelector('.mail-pick-item.active');
    if (activeEl) activeEl.scrollIntoView({ block: 'nearest' });
  };

  searchEl.oninput = () => {
    // Từng từ đều phải có mặt, không cần đúng thứ tự: "hoa hoang" tìm ra "HOÀNG THỊ HOA".
    const words = fold(searchEl.value).split(/\s+/).filter(Boolean);
    // Khớp trọn từ trong tên xếp trước ("hoa" → HOÀNG THỊ HOA trước HOÀNG PHƯƠNG MINH VÂN).
    const whole = (it) => {
      const toks = fold(it.name).split(/\s+/);
      return words.filter((w) => toks.includes(w)).length;
    };
    currentMatches = words.length
      ? allItems.filter((it) => {
        const hay = fold([it.name, it.email, it.title].join(' '));
        return words.every((w) => hay.includes(w));
      }).map((it, i) => [it, whole(it), i]).sort((a, b) => b[1] - a[1] || a[2] - b[2]).map(([it]) => it)
      : allItems;
    activeIndex = currentMatches.length > 0 ? 0 : -1;
    renderList();
  };

  wrapEl.onkeydown = (e) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (currentMatches.length > 0) {
        activeIndex = Math.min(activeIndex + 1, currentMatches.length - 1);
        updateActive();
      }
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      if (currentMatches.length > 0) {
        activeIndex = Math.max(activeIndex - 1, 0);
        updateActive();
      }
    } else if (e.key === 'Enter') {
      if (document.activeElement === closeBtn) return;
      e.preventDefault();
      if (activeIndex >= 0 && currentMatches[activeIndex]) {
        choose(currentMatches[activeIndex]);
      }
    }
  };

  renderList();
}

/**
 * Soạn email cho ứng viên / nhân sự / offer. candidate = giá trị đang hiện trên drawer (kể cả chưa lưu).
 * Hai cách gửi như app cũ: mở Gmail soạn sẵn, hoặc máy chủ gửi luôn (khi đã cấu hình gửi thư).
 */
export async function composeEmail({ candidate = null, offer = null, employee = null, templateKey = null } = {}) {
  let curCandidate = candidate;
  let curOffer = offer;
  let curEmployee = employee;

  let templates = [];
  try { templates = (await get('/api/email-templates')).data; } catch (err) { return toast(err.message, 6000); }
  let key = templateKey || (curCandidate && !curOffer ? 'interview_invite' : 'offer_letter');
  if (templates.length && !templates.some((t) => t.key === key)) key = templates[0].key;

  const context = curOffer ? { offer_id: curOffer.id }
    : curEmployee ? { employee_id: curEmployee.id }
      : { candidate: { full_name: curCandidate?.full_name || '', email: curCandidate?.email || '', current_title: curCandidate?.current_title || '', job_id: curCandidate?.job_id || null } };
  const draft = (k) => post('/api/mail/draft', { ...context, template_key: k || null });

  let first;
  try { first = await draft(key); } catch (err) { return toast(err.message, 6000); }

  let recipientName = 'Chưa chọn';
  let recipientGroup = '—';
  if (curOffer) {
    recipientName = curOffer.candidate_name || '';
    recipientGroup = 'Offer';
  } else if (curEmployee) {
    recipientName = curEmployee.full_name || '';
    recipientGroup = 'Nhân sự';
  } else if (curCandidate) {
    recipientName = curCandidate.full_name || '';
    recipientGroup = 'Ứng viên';
  }

  openModal('Soạn email', `
    <div class="field"><label for="emTpl">Mẫu thư</label><select id="emTpl">
      ${templates.length ? templates.map((t) => `<option value="${esc(t.key)}" ${t.key === key ? 'selected' : ''}>${esc(t.name)}</option>`).join('')
        : '<option value="">— chưa có mẫu thư —</option>'}</select></div>
    <div class="field"><div class="mail-pick-recipient"><span id="emRecText" class="mail-pick-recipient-label">Người nhận: <strong>${esc(recipientName)}</strong> (${recipientGroup})</span><button type="button" class="btn sm" id="emChangeRec">Đổi người nhận</button></div></div>
    <div class="row2">
      <div class="field"><label for="emTo">Gửi tới *</label><input id="emTo" type="email" value="${esc(first.to)}" placeholder="email@..."></div>
      <div class="field"><label for="emCc">CC</label><input id="emCc" placeholder="không bắt buộc"></div>
    </div>
    <div class="field"><label for="emSub">Tiêu đề</label><input id="emSub" value="${esc(first.subject)}"></div>
    <div class="field"><label for="emBody">Nội dung</label><textarea id="emBody" rows="14">${esc(first.body)}</textarea></div>
    <div id="emWarn" class="meta mail-warntext"></div>
    <div class="actions">
      <button type="button" class="btn" id="emCancel">Đóng</button>
      <button type="button" class="btn" id="emGmail">Mở trong Gmail</button>
      <button type="button" class="btn primary hide" id="emSend">Gửi ngay</button>
    </div>
    <div class="meta" style="margin-top:8px">Gmail mở sẵn thư đã điền; bấm Gửi trong Gmail là xong. Thư sẽ nằm trong hộp Sent của bạn.</div>`);

  const warnText = (dft) => {
    const parts = [];
    if (!dft.to) parts.push('Người nhận chưa có email (nhập ô "Gửi tới" trước khi gửi)');
    if (!dft.template_found && templates.length) parts.push('Không tìm thấy mẫu thư này');
    if (dft.missing?.length) parts.push('Thiếu dữ liệu: ' + dft.missing.join(', ') + ' (hiện dấu "…", sửa tay trước khi gửi)');
    if (dft.defaulted?.length) parts.push('Thư đang dùng giá trị mặc định: ' + dft.defaulted.join('; ') + ' — kiểm tra trước khi gửi');
    return parts.join(' · ');
  };
  $('emWarn').textContent = warnText(first);

  $('emChangeRec').onclick = () => {
    pickRecipient({
      templateKey: $('emTpl')?.value || key,
      onSelect: (picked) => {
        const nextArgs = { templateKey: $('emTpl')?.value || key };
        if (picked.type === 'candidate') {
          nextArgs.candidate = { id: picked.raw.id, full_name: picked.raw.full_name || '', email: picked.raw.email || '', current_title: picked.raw.current_title || picked.raw.job?.title || '', job_id: picked.raw.job_id || null };
        } else if (picked.type === 'employee') {
          nextArgs.employee = picked.raw;
        } else if (picked.type === 'offer') {
          nextArgs.offer = picked.raw;
        }
        composeEmail(nextArgs);
      },
      onCancel: () => {
        composeEmail({ candidate: curCandidate, employee: curEmployee, offer: curOffer, templateKey: $('emTpl')?.value || key });
      },
    });
  };

  // Đổi mẫu: dựng lại tiêu đề + nội dung (bỏ chỗ đã sửa tay), như app cũ.
  $('emTpl').onchange = async () => {
    const k = $('emTpl').value;
    try {
      const d = await draft(k);
      if ($('emTpl')?.value !== k) return; // người dùng đã chọn mẫu khác trong lúc chờ
      $('emSub').value = d.subject; $('emBody').value = d.body;
      $('emWarn').textContent = warnText(d);
    } catch (err) { toast(err.message, 6000); }
  };
  $('emCancel').onclick = closeAll;

  const row = () => ({
    candidate_id: curCandidate?.id || null, employee_id: curEmployee?.id || null, offer_id: curOffer?.id || null,
    template_key: $('emTpl').value || null, to: $('emTo').value.trim(), cc: $('emCc').value.trim(),
    subject: $('emSub').value.trim(), body: $('emBody').value,
  });
  const validate = () => {
    if (!perm('mail', 'create')) {
      toast(`Vai trò "${session.role?.label || ''}" không có quyền tạo mới ở nhóm "Thư & Email"`, 5000);
      return false;
    }
    if (!EMAIL_RE.test($('emTo').value.trim())) { toast('Email người nhận chưa hợp lệ'); return false; }
    if (!$('emSub').value.trim()) { toast('Chưa có tiêu đề'); return false; }
    return true;
  };

  $('emGmail').onclick = async () => {
    if ($('emGmail').disabled || !validate()) return;
    const r = row();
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
    submitting($('emGmail'), async () => {
      try {
        await post('/api/mail/gmail', r);
        toast('Đã mở Gmail và ghi vào lịch sử');
      } catch (err) {
        toast('Mở Gmail OK nhưng ghi log lỗi: ' + firstError(err), 6000);
      }
      closeAll();
      st.reload?.();
    });
  };

  const cfg = await probeServer();
  const send = $('emSend');
  if (!cfg || !send || !isHR() || !perm('mail', 'create')) return;
  send.classList.remove('hide');
  // Kênh máy chủ đang dùng: Gmail của chính người dùng (đã kết nối Google) ưu tiên hơn SMTP.
  send.textContent = cfg.channel === 'gmail_api' ? `Gửi qua Gmail (${cfg.from})` : `Gửi ngay (${cfg.from})${cfg.test_mode ? ' — chế độ thử' : ''}`;
  if (cfg.channel === 'gmail_api') send.title = 'Thư gửi từ Gmail của bạn và nằm trong hộp "Đã gửi".';
  else if (cfg.test_mode) send.title = 'Máy chủ chưa cấu hình SMTP: thư chỉ được ghi vào log, không tới người nhận.';
  send.onclick = () => {
    if (!validate()) return;
    const r = row();
    submitting(send, async () => {
      try {
        const res = await post('/api/mail/send', r);
        closeAll();
        toast('Đã gửi email tới ' + r.to + (res?.data?.channel === 'gmail_api' ? ' (Gmail)' : ''));
      } catch (err) {
        toast(err.code === 'send_failed' ? err.message : 'Gửi lỗi: ' + firstError(err), 7000);
      }
      st.reload?.();
    });
  };
}

/* =================== MẪU THƯ =================== */
const TPL_SPEC = (creating) => [
  ...(creating ? [{ k: 'key', label: 'Mã mẫu (không dấu, không khoảng trắng) *', hint: 'vd: probation_result' }] : []),
  { k: 'name', label: 'Tên mẫu *' },
  { k: 'subject', label: 'Tiêu đề *', wide: true },
  { k: 'body', label: 'Nội dung *', type: 'textarea', rows: 16, wide: true },
];

export async function templateList() {
  let res;
  try { res = await get('/api/email-templates'); } catch (err) { return toast(err.message, 6000); }
  const hr = isHR();
  openModal('Mẫu thư', `
    ${hr && perm('mail', 'create') ? '<div class="actions" style="margin:0 0 10px"><button type="button" class="btn primary sm" id="tlNew">+ Mẫu mới</button></div>' : ''}
    ${res.data.map((t) => `
    <div class="panel" style="margin-bottom:10px"><h4>${esc(t.name)} ${t.system ? '<span class="tag">hệ thống</span>' : ''}</h4>
      <div class="meta">Mã: ${esc(t.key)} · Tiêu đề: ${esc(t.subject)}</div>
      <div class="actions">
        ${perm('mail', 'create') ? `<button type="button" class="btn sm primary" data-tsend="${esc(t.key)}">Gửi</button>` : ''}
        ${hr && perm('mail', 'delete') && !t.system ? `<button type="button" class="btn sm danger" data-tdel="${esc(t.id)}">Xoá</button>` : ''}
        ${hr && perm('mail', 'edit') ? `<button type="button" class="btn sm" data-tpl="${esc(t.id)}">Sửa</button>` : ''}
      </div></div>`).join('') || '<div class="empty">Chưa có mẫu thư nào.</div>'}
    <div class="meta">Biến dùng được: ${esc(res.vars.map((v) => '{{' + v + '}}').join(', '))}</div>
    <div class="actions"><button type="button" class="btn" id="tlClose">Đóng</button></div>`);
  $('tlClose').onclick = closeAll;
  if ($('tlNew')) $('tlNew').onclick = () => templateForm(null);
  $('mBody').querySelectorAll('[data-tsend]').forEach((b) => {
    b.onclick = () => pickRecipient({ templateKey: b.dataset.tsend, onCancel: templateList });
  });
  $('mBody').querySelectorAll('[data-tpl]').forEach((b) => { b.onclick = () => templateForm(res.data.find((t) => t.id === b.dataset.tpl)); });
  $('mBody').querySelectorAll('[data-tdel]').forEach((b) => {
    b.onclick = async () => {
      const t = res.data.find((x) => x.id === b.dataset.tdel);
      if (!(await confirmBox('Xoá mẫu thư', `Xoá mẫu "${t.name}"? Không khôi phục được.`, { ok: 'Xoá', danger: true }))) return templateList();
      try { await del(`/api/email-templates/${t.id}`); toast('Đã xoá mẫu'); } catch (err) { toast(err.message, 6000); }
      templateList();
    };
  });
}

function templateForm(t) {
  const spec = TPL_SPEC(!t);
  openModal(t ? 'Sửa mẫu — ' + t.name : 'Mẫu thư mới', `<form id="fTpl" novalidate>${fieldsHTML(spec, t || {}, 'm')}
    <div class="meta">Biến: {{ung_vien}}, {{vi_tri}}, {{luong}}… — xem danh sách đầy đủ ở "Mẫu thư". Biến không có dữ liệu hiện dấu "…". Chỗ trống kiểu [Tên Nhân Viên], [Tên ứng viên], [Tên Công ty], [Position Name] cũng được tự điền.</div>
    <div class="actions"><button type="button" class="btn" id="tfBack">Quay lại</button><button class="btn primary" id="tfSave">Lưu</button></div></form>`);
  $('tfBack').onclick = templateList;
  $('fTpl').onsubmit = (e) => {
    e.preventDefault();
    submitting($('tfSave'), async () => {
      const o = readFields(spec, 'm', $('fTpl'));
      // Nội dung giữ nguyên khoảng trắng / xuống dòng đầu-cuối người dùng gõ.
      o.body = $('m_body').value;
      try {
        if (t) await patch(`/api/email-templates/${t.id}`, o); else await post('/api/email-templates', o);
        toast('Đã lưu mẫu');
        templateList();
      } catch (err) {
        showFieldErrors($('fTpl'), err, 'm_');
        if (!Object.keys(err.errors).length) toast(err.message, 6000);
      }
    });
  };
}
