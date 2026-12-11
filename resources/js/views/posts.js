/* Chính sách & thông báo nội bộ — API /api/hr-posts?kind= */
import { del, get, patch, post } from '../core/api.js';
import { $, closeAll, confirmBox, esc, fmtDate, nl, openDrawer, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { openFileViewer } from '../core/fileviewer.js';
import { fieldsHTML, readFields } from '../core/forms.js';
import { isHR, perm } from '../core/session.js';

export const READY = true;

const canWrite = () => isHR() && perm('posts', 'create');
const canEdit = () => isHR() && perm('posts', 'edit');
const canDel = () => isHR() && perm('posts', 'delete');

const POLICY_SPEC = [
  { k: 'code', label: 'Mã *' },
  { k: 'title', label: 'Tên *' },
  { k: 'start_date', label: 'Ngày bắt đầu *', type: 'date' },
  { k: 'end_date', label: 'Ngày kết thúc', type: 'date' },
  { k: 'body', label: 'Ghi chú', type: 'textarea', wide: true, rows: 4 },
];

const NOTICE_SPEC = [
  { k: 'title', label: 'Tiêu đề *' },
  { k: 'start_date', label: 'Ngày đăng *', type: 'date' },
  { k: 'end_date', label: 'Hiển thị đến', type: 'date' },
  { k: 'pinned', label: 'Ghim', type: 'select', opts: [['false', 'Không'], ['true', 'Có']] },
  { k: 'body', label: 'Nội dung', type: 'textarea', wide: true, rows: 8 },
];

const statusClass = (s) => (s === 'active' ? 'ok' : s === 'pending' ? 'soon' : 'warn');

const noticeStatusLabel = (p) => {
  if (p.effective_status === 'pending') return 'Chưa hiển thị';
  if (p.effective_status === 'expired') return 'Đã ẩn';
  return 'Đang hiển thị';
};

function openPostFile(p) {
  if (!p.has_file) return;
  openFileViewer({
    url: `/api/hr-posts/${p.id}/file`,
    filename: p.file_name || 'file',
    title: p.title,
  });
}

function fileRowHTML(p, prefix) {
  if (!canEdit()) {
    return p.has_file
      ? `<button type="button" class="btn sm" data-vf="${esc(p.id)}">Xem</button>`
      : '';
  }
  return `<div class="hp-file-row">
    ${p.has_file ? `<span class="meta">${esc(p.file_name || 'File')}</span>
      <button type="button" class="btn sm" data-vf="${esc(p.id)}">Xem</button>
      <button type="button" class="btn sm danger" data-df="${esc(p.id)}">Gỡ file</button>` : ''}
    <label class="btn sm"><input type="file" hidden id="${prefix}FileUp" accept=".pdf,.docx,.jpg,.jpeg,.png">Tải file lên</label>
  </div>`;
}

function wireFileActions(p, prefix, reload) {
  document.querySelectorAll(`[data-vf="${p.id}"]`).forEach((b) => { b.onclick = () => openPostFile(p); });
  const delBtn = document.querySelector(`[data-df="${p.id}"]`);
  if (delBtn) {
    delBtn.onclick = () => confirmBox('Gỡ file đính kèm?', async () => {
      await del(`/api/hr-posts/${p.id}/file`);
      toast('Đã gỡ file');
      reload();
    });
  }
  const up = $(`${prefix}FileUp`);
  if (up) {
    up.onchange = () => {
      const f = up.files?.[0];
      if (!f) return;
      const fd = new FormData();
      fd.append('file', f);
      submitting(up.closest('label'), async () => {
        try {
          await post(`/api/hr-posts/${p.id}/file`, fd);
          toast('Đã tải file lên');
          reload();
        } catch (err) { toast(err.message, 6000); }
      });
    };
  }
}

function openPolicyForm(p, reload) {
  const isNew = !p;
  openModal(isNew ? 'Thêm chính sách' : 'Sửa chính sách', `<form id="hpPolF" novalidate>
    <div class="row2">${fieldsHTML(POLICY_SPEC, p || {})}</div>
    ${isNew ? '' : fileRowHTML(p, 'hpPol')}
    <div class="actions"><button type="button" class="btn" id="hpPolCancel">Huỷ</button>
      <button class="btn primary" id="hpPolSave">Lưu</button></div></form>`);
  $('hpPolCancel').onclick = closeAll;
  if (!isNew) wireFileActions(p, 'hpPol', () => { closeAll(); openPolicyDrawer(p.id, reload); });
  $('hpPolF').onsubmit = (e) => {
    e.preventDefault();
    submitting($('hpPolSave'), async () => {
      try {
        const fields = readFields(POLICY_SPEC);
        const r = isNew
          ? await post('/api/hr-posts', { ...fields, kind: 'policy' })
          : await patch(`/api/hr-posts/${p.id}`, fields);
        closeAll();
        toast(isNew ? 'Đã thêm chính sách' : 'Đã lưu');
        await reload();
        openPolicyDrawer(r.data.id, reload);
      } catch (err) { showFieldErrors($('hpPolF'), err); if (!Object.keys(err.errors || {}).length) toast(err.message, 6000); }
    });
  };
}

async function openPolicyDrawer(id, reload) {
  const p = (await get(`/api/hr-posts/${id}`)).data;
  const edit = canEdit();
  openDrawer(p.title, `<form id="hpPolD" novalidate><div class="row2">${fieldsHTML(POLICY_SPEC, p)}</div>
    ${fileRowHTML(p, 'hpPolD')}
    <div class="actions">
      ${canDel() ? '<button type="button" class="btn danger" id="hpPolDel">Xoá</button>' : ''}
      ${edit ? '<button class="btn primary" id="hpPolDSave">Lưu</button>' : ''}</div></form>`);
  if (!edit) $('hpPolD').querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });
  wireFileActions(p, 'hpPolD', () => openPolicyDrawer(id, reload));
  $('hpPolD').onsubmit = (e) => {
    e.preventDefault();
    if (!edit) return;
    submitting($('hpPolDSave'), async () => {
      try {
        await patch(`/api/hr-posts/${p.id}`, readFields(POLICY_SPEC));
        toast('Đã lưu');
        await reload();
        openPolicyDrawer(id, reload);
      } catch (err) { showFieldErrors($('hpPolD'), err); if (!Object.keys(err.errors || {}).length) toast(err.message, 6000); }
    });
  };
  if ($('hpPolDel')) {
    $('hpPolDel').onclick = () => confirmBox('Xoá chính sách này?', async () => {
      await del(`/api/hr-posts/${p.id}`);
      closeAll();
      toast('Đã xoá');
      reload();
    });
  }
}

export async function renderPolicies(view, toolbar) {
  let rows = [];
  let q = '';
  toolbar.innerHTML = `<input type="search" id="hpPolQ" placeholder="Tìm mã, tên...">
    <button type="button" class="btn sm" id="hpPolHelp" title="Trợ giúp">?</button>
    <span class="spacer"></span>
    ${canWrite() ? '<button class="btn primary" id="hpPolAdd">Thêm</button>' : ''}`;

  const hit = (p) => !q || [p.code, p.title].some((k) => String(k || '').toLowerCase().includes(q));

  const draw = () => {
    const list = rows.filter(hit);
    view.innerHTML = list.length ? `<div class="tbl-wrap"><table class="grid hp-pol"><thead><tr>
      <th>Mã</th><th>Tên</th><th>Ngày bắt đầu</th><th>Ngày kết thúc</th><th>Trạng thái</th><th>File</th></tr></thead><tbody>
      ${list.map((p) => `<tr data-id="${esc(p.id)}" class="hp-row" tabindex="0">
        <td>${esc(p.code)}</td><td>${esc(p.title)}</td>
        <td>${esc(fmtDate(p.start_date))}</td>
        <td>${p.end_date ? esc(fmtDate(p.end_date)) : ''}</td>
        <td><span class="tag ${statusClass(p.effective_status)}">${esc(p.status_label)}</span></td>
        <td>${p.has_file ? `<button type="button" class="btn sm hp-view-file" data-id="${esc(p.id)}">Xem</button>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="empty">${rows.length ? 'Không có chính sách phù hợp.' : (canWrite() ? 'Chưa có chính sách. Bấm Thêm để tạo mới.' : 'Chưa có chính sách.')}</div>`;
    view.querySelectorAll('.hp-row').forEach((tr) => {
      const open = () => openPolicyDrawer(tr.dataset.id, reload);
      tr.onclick = (e) => { if (e.target.closest('.hp-view-file')) return; open(); };
      tr.onkeydown = (e) => { if (e.key === 'Enter') open(); };
    });
    view.querySelectorAll('.hp-view-file').forEach((b) => {
      b.onclick = (e) => {
        e.stopPropagation();
        const p = rows.find((x) => x.id === b.dataset.id);
        if (p) openPostFile(p);
      };
    });
  };

  const reload = async () => { rows = (await get('/api/hr-posts?kind=policy')).data; draw(); };

  $('hpPolQ').oninput = (e) => { q = e.target.value.trim().toLowerCase(); draw(); };
  if ($('hpPolAdd')) $('hpPolAdd').onclick = () => openPolicyForm(null, reload);
  $('hpPolHelp').onclick = () => {
    openModal('Trợ giúp', `<p>Chính sách có ngày bắt đầu và ngày kết thúc (tuỳ chọn). Trạng thái tính theo ngày hệ thống.</p>
      <div class="actions"><button type="button" class="btn" id="hpPolHelpClose">Đóng</button></div>`);
    $('hpPolHelpClose').onclick = closeAll;
  };
  await reload();
}

function openNoticeForm(p, reload) {
  const isNew = !p;
  const form = { ...p, pinned: String(p?.pinned ?? false) };
  openModal(isNew ? 'Thêm thông báo' : 'Sửa thông báo', `<form id="hpNotF" novalidate>
    <div class="row2">${fieldsHTML(NOTICE_SPEC, form)}</div>
    ${isNew ? '' : fileRowHTML(p, 'hpNot')}
    <div class="actions"><button type="button" class="btn" id="hpNotCancel">Huỷ</button>
      <button class="btn primary" id="hpNotSave">Lưu</button></div></form>`);
  $('hpNotCancel').onclick = closeAll;
  if (!isNew) wireFileActions(p, 'hpNot', () => { closeAll(); openNoticeDetail(p.id, reload); });
  $('hpNotF').onsubmit = (e) => {
    e.preventDefault();
    submitting($('hpNotSave'), async () => {
      try {
        const o = readFields(NOTICE_SPEC);
        const body = { ...o, pinned: o.pinned === 'true' };
        const r = isNew
          ? await post('/api/hr-posts', { ...body, kind: 'notice' })
          : await patch(`/api/hr-posts/${p.id}`, body);
        closeAll();
        toast(isNew ? 'Đã thêm thông báo' : 'Đã lưu');
        await reload();
        openNoticeDetail(r.data.id, reload);
      } catch (err) { showFieldErrors($('hpNotF'), err); if (!Object.keys(err.errors || {}).length) toast(err.message, 6000); }
    });
  };
}

async function openNoticeDetail(id, reload) {
  const p = (await get(`/api/hr-posts/${id}`)).data;
  const edit = canEdit();
  openDrawer(p.pinned ? `Ghim: ${p.title}` : p.title, `<div class="hp-notice-detail">
    <div class="meta">${esc(fmtDate(p.start_date))}${p.end_date ? ' — ' + esc(fmtDate(p.end_date)) : ''}</div>
  ${isHR() ? `<div style="margin:8px 0"><span class="tag ${statusClass(p.effective_status)}">${esc(noticeStatusLabel(p))}</span></div>` : ''}
    <div class="hp-notice-body">${nl(p.body || '')}</div>
    ${p.has_file ? `<div style="margin-top:12px"><button type="button" class="btn sm" id="hpNotViewF">Xem file đính kèm</button></div>` : ''}
    ${edit ? `<form id="hpNotD" novalidate style="margin-top:18px"><div class="row2">${fieldsHTML(NOTICE_SPEC, { ...p, pinned: String(p.pinned) })}</div>
      ${fileRowHTML(p, 'hpNotD')}
      <div class="actions">
        ${canDel() ? '<button type="button" class="btn danger" id="hpNotDel">Xoá</button>' : ''}
        <button class="btn primary" id="hpNotDSave">Lưu</button></div></form>` : ''}
  </div>`);
  if ($('hpNotViewF')) $('hpNotViewF').onclick = () => openPostFile(p);
  if (edit) {
    wireFileActions(p, 'hpNotD', () => openNoticeDetail(id, reload));
    $('hpNotD').onsubmit = (e) => {
      e.preventDefault();
      submitting($('hpNotDSave'), async () => {
        try {
          const o = readFields(NOTICE_SPEC);
          await patch(`/api/hr-posts/${p.id}`, { ...o, pinned: o.pinned === 'true' });
          toast('Đã lưu');
          await reload();
          openNoticeDetail(id, reload);
        } catch (err) { showFieldErrors($('hpNotD'), err); if (!Object.keys(err.errors || {}).length) toast(err.message, 6000); }
      });
    };
    if ($('hpNotDel')) {
      $('hpNotDel').onclick = () => confirmBox('Xoá thông báo này?', async () => {
        await del(`/api/hr-posts/${p.id}`);
        closeAll();
        toast('Đã xoá');
        reload();
      });
    }
  }
}

export async function renderNotices(view, toolbar) {
  let rows = [];
  let q = '';
  toolbar.innerHTML = `<input type="search" id="hpNotQ" placeholder="Tìm tiêu đề...">
    <button type="button" class="btn sm" id="hpNotHelp" title="Trợ giúp">?</button>
    <span class="spacer"></span>
    ${canWrite() ? '<button class="btn primary" id="hpNotAdd">Thêm</button>' : ''}`;

  const hit = (p) => !q || String(p.title || '').toLowerCase().includes(q);

  const draw = () => {
    const list = rows.filter(hit);
    view.innerHTML = list.length ? `<div class="hp-notice-list">${list.map((p) => `
      <div class="panel hp-notice-card" data-id="${esc(p.id)}" tabindex="0">
        ${p.pinned ? '<span class="tag ok hp-pin">Ghim</span>' : ''}
        <h4>${esc(p.title)}</h4>
        <div class="meta">${esc(fmtDate(p.start_date))}</div>
        <p class="hp-notice-snippet">${esc((p.body || '').replace(/\s+/g, ' ').slice(0, 160))}${(p.body || '').length > 160 ? '…' : ''}</p>
      </div>`).join('')}</div>`
      : `<div class="empty">${rows.length ? 'Không có thông báo phù hợp.' : (canWrite() ? 'Chưa có thông báo. Bấm Thêm để đăng.' : 'Chưa có thông báo.')}</div>`;
    view.querySelectorAll('.hp-notice-card').forEach((card) => {
      const open = () => openNoticeDetail(card.dataset.id, reload);
      card.onclick = open;
      card.onkeydown = (e) => { if (e.key === 'Enter') open(); };
    });
  };

  const reload = async () => { rows = (await get('/api/hr-posts?kind=notice')).data; draw(); };

  $('hpNotQ').oninput = (e) => { q = e.target.value.trim().toLowerCase(); draw(); };
  if ($('hpNotAdd')) $('hpNotAdd').onclick = () => openNoticeForm(null, reload);
  $('hpNotHelp').onclick = () => {
    openModal('Trợ giúp', `<p>Thông báo mới và ghim hiển thị trước. Chỉ bài đang trong thời gian hiển thị mới thấy với nhân viên thường.</p>
      <div class="actions"><button type="button" class="btn" id="hpNotHelpClose">Đóng</button></div>`);
    $('hpNotHelpClose').onclick = closeAll;
  };
  await reload();
}