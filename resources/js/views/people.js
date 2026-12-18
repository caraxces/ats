/*
 * Hồ sơ nhân sự — chuyển từ viewPeople/openEmployee (index.html:743-810), contractsSectionHTML/openContract
 * (index.html:964-1005) và openEmployeeDocs "Hồ sơ & giấy tờ" (index.html:2010-2094) của app cũ.
 * Backend là hàng rào thật: ghi hồ sơ, hợp đồng, hồ sơ riêng & giấy tờ đều cần vai trò gốc admin/hr + đúng quyền.
 */
import { del, get, patch, post, put } from '../core/api.js';
import { addDays, dayDiff, today } from '../core/dates.js';
import { $, closeAll, confirmBox, esc, fmtDate, openDrawer, openModal, showFieldErrors, submitting, toast } from '../core/dom.js';
import { wireXlsx, xlsxBar } from '../core/excel.js';
import { openFileViewer } from '../core/fileviewer.js';
import { fieldsHTML, readFields } from '../core/forms.js';
import { isHR, perm } from '../core/session.js';

export const READY = true;

export const STATUS_LABEL = { probation: 'Thử việc', active: 'Chính thức', left: 'Đã nghỉ' };
export const CONTRACT_TYPES = {
  thu_viec: 'Thử việc', xd_12: 'Xác định 12 tháng', xd_24: 'Xác định 24 tháng',
  khong_xd: 'Không xác định thời hạn', thoi_vu: 'Thời vụ / dịch vụ',
};
export const CONTRACT_STATUS = {
  draft: 'Nháp',
  active: 'Hiệu lực',
  progress: 'Progress',
  expired: 'Hết hạn',
  terminated: 'Đã chấm dứt',
};
const RESULT_LABEL = { pass: 'Đạt — ký chính thức', extend: 'Gia hạn thử việc', fail: 'Không đạt' };
const DOC_TYPES = [
  ['cccd', 'CCCD'],
  ['hinh_anh', 'Hình ảnh'],
  ['so_yeu', 'Sơ yếu lý lịch (CV)'],
  ['kham_sk_xin_viec', 'Khám sức khỏe xin việc'],
  ['kham_suc_khoe', 'Khám sức khỏe định kỳ'],
  ['bang_cap', 'Bằng cấp / Chứng nhận'],
  ['danh_gia_pv', 'Đánh giá phỏng vấn'],
  ['danh_gia_tv', 'Đánh giá thử việc'],
  ['job_offer', 'Job Offer'],
  ['bien_ban_ts', 'Biên bản nhận tài sản'],
  ['hop_dong', 'Hợp đồng đã ký'],
  ['bhxh', 'Giấy tờ BHXH'],
  ['khac', 'Khác'],
];
const ASSET_TYPES = {
  laptop: 'Laptop',
  desktop: 'Desktop',
  sac: 'Sạc (charger)',
  man_hinh: 'Màn hình',
  chuot: 'Chuột',
  ban_phim: 'Bàn phím',
  khac: 'Khác',
};
const ASSET_SPEC = [
  { k: 'asset_type', label: 'Loại *', type: 'select', opts: Object.entries(ASSET_TYPES) },
  { k: 'brand', label: 'Hãng' },
  { k: 'serial_no', label: 'Số seri' },
  { k: 'asset_code', label: 'Mã tài sản' },
  { k: 'received_on', label: 'Ngày nhận *', type: 'date' },
  { k: 'returned_on', label: 'Ngày trả', type: 'date' },
  { k: 'note', label: 'Ghi chú', type: 'textarea', wide: true, rows: 2 },
];
const DEP_SPEC = [
  { k: 'full_name', label: 'Họ tên *' },
  { k: 'relationship', label: 'Quan hệ *', type: 'select', opts: ['Con', 'Vợ/Chồng', 'Cha', 'Mẹ', 'Khác'].map((x) => [x, x]) },
  { k: 'dob', label: 'Ngày sinh', type: 'date' },
  { k: 'tax_code', label: 'MST người phụ thuộc' },
  { k: 'id_number', label: 'Số CCCD' },
  { k: 'from_month', label: 'Giảm trừ từ tháng', type: 'month' },
  { k: 'to_month', label: 'Đến tháng', type: 'month' },
  { k: 'note', label: 'Ghi chú', type: 'textarea', wide: true, rows: 2 },
];
const MAX_DOC_BYTES = 15 * 1024 * 1024;
const CON_FILE_ACCEPT = '.pdf,.docx,.jpg,.jpeg,.png';
const conFileUrl = (id) => `/api/contracts/${id}/file`;
const MAX_PHOTO_BYTES = 5 * 1024 * 1024;

/** Chữ viết tắt avatar (2 chữ — giống sơ đồ tổ chức). */
function empInitials(name) {
  const w = String(name || '').trim().split(/\s+/).filter(Boolean);
  if (!w.length) return '?';
  if (w.length === 1) return w[0].slice(0, 2).toUpperCase();
  return (w[0][0] + w[w.length - 1][0]).toUpperCase();
}
function empAvColor(name) {
  let h = 0;
  const s = String(name || '');
  for (let i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) >>> 0;
  return `hsl(${h % 360} 42% 86%)`;
}

function empAvatarInnerHTML(e, px) {
  if (e.photo_url) {
    return `<img src="${esc(e.photo_url)}" alt="" width="${px}" height="${px}" loading="lazy">`;
  }
  return esc(empInitials(e.full_name));
}

function empAvatarHTML(e, size, idAttr = '') {
  const px = size === 'lg' ? 72 : 28;
  const cls = size === 'lg' ? 'emp-av emp-av--lg' : 'emp-av emp-av--sm';
  const id = idAttr ? ` id="${esc(idAttr)}"` : '';
  if (e.photo_url) {
    return `<span class="${cls}"${id}>${empAvatarInnerHTML(e, px)}</span>`;
  }
  return `<span class="${cls} emp-av--initials"${id} style="background:${empAvColor(e.full_name)}">${empAvatarInnerHTML(e, px)}</span>`;
}

function patchEmployeeInList(st, data) {
  const i = st.employees.findIndex((x) => x.id === data.id);
  if (i >= 0) st.employees[i] = { ...st.employees[i], ...data };
}

function wireEmployeePhoto(id, ctx) {
  const canPhoto = isHR() && canEmp('edit');
  if (!canPhoto) return;
  const refreshAvRow = () => {
    const emp = ctx.st.employees.find((x) => x.id === id);
    const row = document.querySelector('.emp-av-row');
    if (!row || !emp) return;
    const btns = `<div class="emp-av-actions">
        <button type="button" class="btn sm" id="ePhotoUp">${emp.photo_url ? 'Đổi ảnh' : 'Tải ảnh'}</button>
        ${emp.photo_url ? '<button type="button" class="btn sm danger" id="ePhotoDel">Xoá ảnh</button>' : ''}
      </div>`;
    row.innerHTML = empAvatarHTML(emp, 'lg', 'eAv') + btns;
    wireEmployeePhoto(id, ctx);
  };
  const pick = () => {
    const inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp';
    inp.onchange = () => {
      const f = inp.files[0];
      if (!f) return;
      if (f.size > MAX_PHOTO_BYTES) return toast('Ảnh tối đa 5 MB', 5000);
      const fd = new FormData();
      fd.append('photo', f);
      const btn = $('ePhotoUp');
      submitting(btn, async () => {
        try {
          const res = await post(`/api/employees/${id}/photo`, fd);
          patchEmployeeInList(ctx.st, res.data);
          refreshAvRow();
          toast('Đã cập nhật ảnh đại diện');
          ctx.draw?.();
        } catch (err) {
          toast(err.first('photo') || err.message, 6000);
        }
      });
    };
    inp.click();
  };
  if ($('ePhotoUp')) $('ePhotoUp').onclick = pick;
  if ($('ePhotoDel')) {
    $('ePhotoDel').onclick = async () => {
      const ok = await confirmBox('Xoá ảnh', 'Xoá ảnh đại diện của nhân sự này?', { ok: 'Xoá', danger: true });
      if (!ok) return;
      submitting($('ePhotoDel'), async () => {
        try {
          const res = await del(`/api/employees/${id}/photo`);
          patchEmployeeInList(ctx.st, res.data);
          refreshAvRow();
          toast('Đã xoá ảnh');
          ctx.draw?.();
        } catch (err) { toast(err.message, 6000); }
      });
    };
  }
}

export const money = (n) => (n == null || n === '' ? '' : Number(n).toLocaleString('vi-VN'));

/** Ghi hồ sơ / hợp đồng: backend đòi vai trò gốc admin|hr (RLS is_hr cũ) cộng quyền trong ma trận. */
const canEmp = (a) => isHR() && perm('employees', a);
const canCon = (a) => isHR() && perm('contracts', a);

/** EMP_SPEC (index.html:745-760). Ô quản lý bỏ chính nhân sự đang sửa (selfId). */
export function empSpec(employees, selfId = null) {
  return [
    { k: 'full_name', label: 'Họ tên *' },
    { k: 'employee_code', label: 'Mã nhân viên' },
    { k: 'title', label: 'Chức danh' },
    { k: 'level', label: 'Cấp bậc', type: 'select', opts: [['', '—'], ['Director', 'Director'], ['Manager', 'Manager'], ['Leader', 'Leader'], ['Staff', 'Staff'], ['Intern', 'Intern']] },
    { k: 'department', label: 'Phòng ban' },
    { k: 'business_unit', label: 'Ngành hàng / BU' },
    { k: 'email', label: 'Email công ty' },
    { k: 'phone', label: 'Điện thoại' },
    { k: 'manager_id', label: 'Quản lý trực tiếp', type: 'select', opts: [['', '— không có —'],
      ...employees.filter((e) => e.id !== selfId).map((e) => [e.id, e.full_name + (e.title ? ` (${e.title})` : '')])] },
    { k: 'start_date', label: 'Ngày vào làm', type: 'date' },
    { k: 'employment_type', label: 'Loại hình', type: 'select', opts: [['', '—'], ['Full-time', 'Full-time'], ['Part-time', 'Part-time'], ['Thực tập', 'Thực tập'], ['Thời vụ', 'Thời vụ']] },
    { k: 'status', label: 'Trạng thái', type: 'select', opts: Object.entries(STATUS_LABEL) },
    { k: 'location', label: 'Nơi làm việc' },
    { k: 'note', label: 'Ghi chú', type: 'textarea', wide: true, rows: 3 },
  ];
}

/** CON_SPEC (index.html:966-976). */
function conSpec(employees) {
  return [
    { k: 'employee_id', label: 'Nhân sự *', type: 'select', opts: [['', '— chọn —'], ...employees.map((e) => [e.id, e.full_name])] },
    { k: 'contract_no', label: 'Contract Number' },
    { k: 'doc_name', label: 'Doc.Name' },
    { k: 'doc_date', label: 'Doc.Date', type: 'date' },
    { k: 'type', label: 'Loại hợp đồng', type: 'select', opts: Object.entries(CONTRACT_TYPES) },
    { k: 'category', label: 'Catogories' },
    { k: 'pic', label: 'PIC' },
    { k: 'doc_seg', label: 'Doc.Seg' },
    { k: 'status', label: 'Contract Status', type: 'select', opts: Object.entries(CONTRACT_STATUS) },
    { k: 'start_date', label: 'Contract Start', type: 'date' },
    { k: 'end_date', label: 'Contract End', type: 'date' },
    { k: 'signed_date', label: 'Contract Sign', type: 'date' },
    { k: 'received_date', label: 'Contract Receive', type: 'date' },
    { k: 'contract_title', label: 'Contract Title' },
    { k: 'contract_dept', label: 'Contract Dept' },
    { k: 'base_salary', label: 'Amount (VND)', type: 'number' },
    { k: 'note', label: 'Ghi chú', type: 'textarea', wide: true, rows: 3 },
  ];
}

/** PRIVATE_SPEC (index.html:2011-2025). */
const PRIVATE_SPEC = [
  { k: 'dob', label: 'Ngày sinh', type: 'date' },
  { k: 'gender', label: 'Giới tính', type: 'select', opts: [['', '—'], ['Nam', 'Nam'], ['Nữ', 'Nữ'], ['Khác', 'Khác']] },
  { k: 'personal_email', label: 'Email cá nhân' },
  { k: 'marital_status', label: 'Tình trạng hôn nhân', type: 'select', opts: [['', '—'], ['Độc thân', 'Độc thân'], ['Có gia đình', 'Có gia đình'], ['Ly hôn', 'Ly hôn'], ['Goá', 'Goá']] },
  { k: 'id_number', label: 'Số CCCD/CMND' },
  { k: 'id_issued_on', label: 'Ngày cấp', type: 'date' },
  { k: 'id_issued_by', label: 'Nơi cấp' },
  { k: 'tax_code', label: 'Mã số thuế cá nhân' },
  { k: 'social_insurance_no', label: 'Số sổ BHXH' },
  { k: 'health_insurance_place', label: 'Nơi KCB ban đầu' },
  { k: 'dependents', label: 'Số người phụ thuộc', type: 'number' },
  { k: 'pit_payer', label: 'Người trả thuế TNCN', type: 'select', opts: [['', '—'], ['company', 'Công ty'], ['employee', 'Nhân viên tự nộp']] },
  { k: 'bank_name', label: 'Ngân hàng' },
  { k: 'bank_branch', label: 'Chi nhánh ngân hàng' },
  { k: 'bank_account', label: 'Số tài khoản' },
  { k: 'permanent_address', label: 'Hộ khẩu thường trú', wide: true },
  { k: 'current_address', label: 'Chỗ ở hiện tại', wide: true },
  { k: 'emergency_contact', label: 'Liên hệ khẩn cấp', wide: true },
];

const statusTag = (s) => `<span class="tag ${s === 'active' ? 'ok' : s === 'left' ? 'warn' : 'soon'}">${esc(STATUS_LABEL[s] || s)}</span>`;
const failMsg = (form, err, prefix) => {
  showFieldErrors(form, err, prefix);
  if (!Object.keys(err.errors || {}).length) toast(err.message, 6000);
};

/* =================== Màn hình chính =================== */

/** ctx.params.id: mở sẵn drawer của nhân sự đó (link "Mở trong Hồ sơ nhân sự" từ tab Nhân sự mới). */
export async function renderPeople(view, toolbar, routeCtx = {}) {
  const st = { employees: [], contracts: [], q: '', error: '' };
  const showContracts = () => isHR() && perm('contracts', 'view');

  toolbar.innerHTML = `<input type="search" id="pq" placeholder="Tìm tên, chức danh, phòng ban, email...">
    <span class="spacer"></span>
    ${canCon('create') ? '<button class="btn" id="btnAddCon">+ Hợp đồng</button>' : ''}
    ${canEmp('create') ? '<button class="btn primary" id="btnAddEmp">+ Nhân sự</button>' : ''}
    ${xlsxBar('employees', { module: 'employees', importable: isHR() })}`;

  const empName = (id) => st.employees.find((e) => e.id === id)?.full_name || '';
  const hit = (e) => !st.q || ['full_name', 'title', 'department', 'email', 'phone', 'employee_code']
    .map((k) => e[k] || '').join(' ').toLowerCase().includes(st.q);

  const draw = () => {
    const rows = st.employees.filter(hit);
    view.innerHTML = st.error ? `<div class="empty">${esc(st.error)}</div>` : rows.length ? `<div class="tbl-wrap"><table class="grid"><thead><tr>
        <th>Họ tên</th><th>Chức danh</th><th>Phòng ban</th><th>Email</th><th>Điện thoại</th><th>Quản lý</th><th>Ngày vào làm</th>${showContracts() ? '<th>Hợp đồng</th>' : ''}<th>Trạng thái</th></tr></thead>
      <tbody>${rows.map((e) => `<tr data-id="${esc(e.id)}" tabindex="0">
        <td><span class="emp-name-cell">${empAvatarHTML(e, 'sm')}<span><b>${esc(e.full_name)}</b>${e.employee_code ? `<div class="meta">${esc(e.employee_code)}</div>` : ''}</span></span></td>
        <td>${esc(e.title)}</td><td>${esc(e.department)}</td>
        <td>${esc(e.email)}</td><td>${esc(e.phone)}</td><td>${esc(empName(e.manager_id))}</td>
        <td class="nowrap">${esc(fmtDate(e.start_date))}</td>
        ${showContracts() ? `<td>${currentContractHTML(st.contracts.filter((c) => c.employee_id === e.id))}</td>` : ''}
        <td>${statusTag(e.status)}</td></tr>`).join('')}</tbody></table></div>`
      : `<div class="empty">${st.employees.length ? 'Không có nhân sự phù hợp.' : 'Chưa có nhân sự nào.'}</div>`;
    view.querySelectorAll('tr[data-id]').forEach((tr) => {
      const open = () => openEmployee(tr.dataset.id, ctx);
      tr.onclick = open;
      tr.onkeydown = (ev) => { if (ev.key === 'Enter') open(); };
    });
    if (showContracts() && !st.error) {
      view.insertAdjacentHTML('beforeend', contractsSectionHTML(st.contracts, st.employees));
      view.querySelectorAll('[data-con]').forEach((tr) => {
        const open = () => openContract(st.contracts.find((c) => c.id === tr.dataset.con), ctx);
        tr.onclick = open;
        tr.onkeydown = (ev) => { if (ev.key === 'Enter') open(); };
      });
      wireXlsx(view, reload);
    }
  };

  const reload = async () => {
    try {
      const [emps, cons] = await Promise.all([
        get('/api/employees'),
        showContracts() ? get('/api/contracts') : Promise.resolve({ data: [] }),
      ]);
      st.employees = emps.data;
      st.contracts = cons.data;
      st.error = '';
    } catch (e) {
      st.error = e.status === 403 ? 'Vai trò của bạn không xem được danh bạ nhân sự.' : e.message;
    }
    draw();
  };
  const ctx = { st, reload, empName, draw };

  $('pq').oninput = (e) => { st.q = e.target.value.trim().toLowerCase(); draw(); };
  if ($('btnAddEmp')) $('btnAddEmp').onclick = () => openNewEmployee(ctx);
  if ($('btnAddCon')) $('btnAddCon').onclick = () => openNewContract(ctx);
  wireXlsx(toolbar, reload);
  await reload();
  const openId = routeCtx.params?.id;
  if (openId) {
    if (st.employees.some((e) => e.id === openId)) openEmployee(openId, ctx);
    else if (!st.error) toast('Không tìm thấy nhân sự này (có thể đã bị xoá).', 5000);
  }
}

/* =================== Nhân sự =================== */

function openNewEmployee(ctx) {
  const spec = empSpec(ctx.st.employees);
  openModal('Thêm nhân sự', `<form id="fEmpNew" novalidate><div class="row2">${fieldsHTML(spec, { status: 'probation', start_date: today() }, 'm')}</div>
    <div class="actions"><button type="button" class="btn" id="mCancel">Huỷ</button><button class="btn primary" id="mSave">Lưu</button></div></form>`);
  $('mCancel').onclick = closeAll;
  $('fEmpNew').onsubmit = (ev) => {
    ev.preventDefault();
    const form = $('fEmpNew');
    const o = readFields(spec, 'm', form);
    if (!o.full_name) return toast('Cần nhập họ tên');
    submitting($('mSave'), async () => {
      try {
        await post('/api/employees', o);
        closeAll(); toast('Đã thêm nhân sự'); ctx.reload();
      } catch (err) { failMsg(form, err, 'm_'); }
    });
  };
}

export async function openEmployee(id, ctx) {
  const e = ctx.st.employees.find((x) => x.id === id);
  if (!e) return;
  const spec = empSpec(ctx.st.employees, id);
  const canEdit = canEmp('edit');
  const canPhoto = isHR() && canEdit;
  const showAssets = isHR() && perm('employees', 'view');
  const photoBtns = canPhoto
    ? `<div class="emp-av-actions">
        <button type="button" class="btn sm" id="ePhotoUp">${e.photo_url ? 'Đổi ảnh' : 'Tải ảnh'}</button>
        ${e.photo_url ? '<button type="button" class="btn sm danger" id="ePhotoDel">Xoá ảnh</button>' : ''}
      </div>`
    : '';
  openDrawer(e.full_name, `<div class="emp-av-row">${empAvatarHTML(e, 'lg', 'eAv')}${photoBtns}</div>
    <form id="fEmp" novalidate><div class="row2">${fieldsHTML(spec, e)}</div>
    <div class="actions">${canEmp('delete') ? '<button type="button" class="btn danger" id="eDel">Xoá</button>' : ''}
      ${isHR() ? '<button type="button" class="btn" id="eDocs">Hồ sơ & giấy tờ</button>' : ''}
      ${canEdit ? '<button class="btn primary" id="eSave">Lưu</button>' : ''}</div></form>
    <div id="eMore" data-emp="${esc(id)}"><p class="empty">Đang tải...</p></div>
    ${showAssets ? `<div id="eAssets" data-emp="${esc(id)}"></div>` : ''}`);
  const form = $('fEmp');
  if (!canEdit) form.querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });

  form.onsubmit = (ev) => {
    ev.preventDefault();
    if (!canEdit) return;
    submitting($('eSave'), async () => {
      try {
        await patch(`/api/employees/${id}`, readFields(spec, 'f', form));
        toast('Đã lưu');
        await ctx.reload();
        openEmployee(id, ctx);
      } catch (err) { failMsg(form, err, 'f_'); }
    });
  };
  if ($('eDel')) {
    $('eDel').onclick = async () => {
      const ok = await confirmBox('Xoá nhân sự', `Xoá nhân sự ${e.full_name}? Không khôi phục được. Hồ sơ & giấy tờ, onboarding, đánh giá thử việc và đơn nghỉ của người này cũng bị xoá. Người đã có hợp đồng thì không xoá được, hãy chuyển trạng thái Đã nghỉ.`, { ok: 'Xoá', danger: true });
      if (!ok) return openEmployee(id, ctx);
      try { await del(`/api/employees/${id}`); closeAll(); toast('Đã xoá'); ctx.reload(); } catch (err) { toast(err.message, 6000); }
    };
  }
  if ($('eDocs')) $('eDocs').onclick = () => openEmployeeDocs(e);
  wireEmployeePhoto(id, ctx);

  if (showAssets) {
    get(`/api/employees/${id}/assets`)
      .then((r) => drawAssets(id, r.assets))
      .catch((err) => { const b = empBox('eAssets', id); if (b) b.innerHTML = `<div class="empty">${esc(err.message)}</div>`; });
  }
  try {
    const r = await get(`/api/employees/${id}`);
    const box = empBox('eMore', id);
    if (box) {
      box.innerHTML = `<div id="eCons"></div>${employeeExtrasHTML(r)}`;
      drawContracts(e, r.contracts || [], ctx);
    }
  } catch (err) {
    const box = empBox('eMore', id);
    if (box) box.innerHTML = `<div class="empty">${esc(err.message)}</div>`;
  }
}

/** Khung trong drawer chỉ khi drawer vẫn đang mở đúng nhân sự đó (tránh vẽ nhầm sang người khác). */
const empBox = (boxId, empId) => {
  const box = $(boxId);
  return box && box.dataset.emp === empId ? box : null;
};

/** Tài sản bàn giao — thao tác ngay trong drawer để không đóng form nhân sự đang mở. */
function drawAssets(id, assets) {
  const box = empBox('eAssets', id);
  if (!box) return;
  const list = Array.isArray(assets) ? assets : [];
  const canAdd = canEmp('create');
  const canEdit = canEmp('edit');
  const canDel = canEmp('delete');
  const hasAct = canEdit || canDel;

  box.innerHTML = `<div class="pp-sec-head">
      <h4 class="ppl-h">Tài sản bàn giao (${list.length})</h4>
      <span class="spacer"></span>
      ${canAdd ? '<button type="button" class="btn sm" id="assetAddBtn">Thêm</button>' : ''}
    </div>
    <div id="assetFormBox"></div>
    ${list.length ? `<div class="tbl-wrap"><table class="grid pp-tbl"><thead><tr>
      <th>Loại</th><th>Hãng</th><th>Số seri</th><th>Mã tài sản</th><th>Ngày nhận</th><th>Ngày trả</th>${hasAct ? '<th></th>' : ''}
    </tr></thead><tbody>${list.map((a) => `<tr>
      <td>${esc(ASSET_TYPES[a.asset_type] || a.asset_type)}</td>
      <td>${esc(a.brand)}</td>
      <td>${esc(a.serial_no)}</td>
      <td>${esc(a.asset_code)}</td>
      <td>${esc(fmtDate(a.received_on))}</td>
      <td>${esc(fmtDate(a.returned_on))}</td>
      ${hasAct ? `<td class="pp-act">
        ${canEdit ? `<button type="button" class="btn sm" data-aedit="${esc(a.id)}">Sửa</button>` : ''}
        ${canDel ? `<button type="button" class="btn sm danger" data-adel="${esc(a.id)}">Xoá</button>` : ''}
      </td>` : ''}
    </tr>`).join('')}</tbody></table></div>` : '<div class="empty">Chưa có tài sản bàn giao</div>'}`;

  const openAssetForm = (asset = null) => {
    const formBox = $('assetFormBox');
    if (!formBox) return;
    const isEdit = !!asset;
    const vals = asset ? {
      ...asset,
      received_on: asset.received_on ? String(asset.received_on).slice(0, 10) : '',
      returned_on: asset.returned_on ? String(asset.returned_on).slice(0, 10) : '',
    } : { asset_type: 'laptop', received_on: today() };
    formBox.innerHTML = `<form id="fAsset" class="pp-asset-form" novalidate>
      <div class="row2">${fieldsHTML(ASSET_SPEC, vals, 'af')}</div>
      <div class="actions">
        <button type="button" class="btn sm" id="afCancel">Huỷ</button>
        <button type="submit" class="btn sm primary" id="afSave">${isEdit ? 'Lưu' : 'Thêm'}</button>
      </div>
    </form>`;
    const form = $('fAsset');
    $('afCancel').onclick = () => { formBox.innerHTML = ''; };
    form.querySelector('input,select,textarea')?.focus();
    form.onsubmit = (ev) => {
      ev.preventDefault();
      const o = readFields(ASSET_SPEC, 'af', form);
      if (!o.asset_type) return toast('Cần chọn loại tài sản');
      if (!o.received_on) {
        toast('Cần nhập ngày nhận');
        form.querySelector('#af_received_on')?.focus();
        return;
      }
      submitting($('afSave'), async () => {
        try {
          const res = isEdit
            ? await patch(`/api/employee-assets/${asset.id}`, o)
            : await post(`/api/employees/${id}/assets`, o);
          drawAssets(id, res?.assets ?? []);
          toast(isEdit ? 'Đã cập nhật tài sản' : 'Đã thêm tài sản');
        } catch (err) { failMsg(form, err, 'af_'); }
      });
    };
  };

  if ($('assetAddBtn')) $('assetAddBtn').onclick = () => openAssetForm();
  box.querySelectorAll('[data-aedit]').forEach((b) => {
    const asset = list.find((x) => String(x.id) === b.dataset.aedit);
    if (asset) b.onclick = () => openAssetForm(asset);
  });
  box.querySelectorAll('[data-adel]').forEach((b) => {
    b.onclick = () => {
      if (!b.dataset.armed) {
        b.dataset.armed = '1';
        b.textContent = 'Bấm lần nữa để xoá';
        setTimeout(() => { if (b.isConnected) { delete b.dataset.armed; b.textContent = 'Xoá'; } }, 4000);
        return;
      }
      submitting(b, async () => {
        try {
          const res = await del(`/api/employee-assets/${b.dataset.adel}`);
          drawAssets(id, res?.assets ?? list.filter((x) => String(x.id) !== b.dataset.adel));
          toast('Đã xoá tài sản');
        } catch (err) { toast(err.message, 6000); }
      });
    };
  });
}

/** Người phụ thuộc thuế TNCN — trong "Hồ sơ & giấy tờ". Thêm/sửa/xoá xong server đếm lại "Số người phụ thuộc". */
function drawDependents(id, deps, count) {
  const box = $('eDeps');
  if (!box) return;
  const list = Array.isArray(deps) ? deps : [];
  const canEdit = canEmp('edit');
  // Ô "Số người phụ thuộc" của form phải theo số mới, kẻo bấm "Lưu hồ sơ" ghi đè lại số cũ.
  if (count != null && $('pv_dependents')) $('pv_dependents').value = count;
  box.innerHTML = `<div class="pp-sec-head">
      <h4 class="ppl-h">Người phụ thuộc (${list.length})</h4>
      <span class="spacer"></span>
      ${canEdit ? '<button type="button" class="btn sm" id="depAddBtn">Thêm</button>' : ''}
    </div>
    <div id="depFormBox"></div>
    ${list.length ? `<div class="tbl-wrap"><table class="grid pp-tbl"><thead><tr>
      <th>Họ tên</th><th>Quan hệ</th><th>Ngày sinh</th><th>MST</th><th>Từ tháng</th><th>Đến tháng</th>${canEdit ? '<th></th>' : ''}
    </tr></thead><tbody>${list.map((d) => `<tr>
      <td>${esc(d.full_name)}</td><td>${esc(d.relationship)}</td><td>${esc(fmtDate(d.dob))}</td>
      <td>${esc(d.tax_code)}</td><td>${esc(d.from_month)}</td><td>${esc(d.to_month)}</td>
      ${canEdit ? `<td class="pp-act"><button type="button" class="btn sm" data-dedit="${esc(d.id)}">Sửa</button>
        <button type="button" class="btn sm danger" data-ddel="${esc(d.id)}">Xoá</button></td>` : ''}
    </tr>`).join('')}</tbody></table></div>` : '<div class="empty">Chưa có người phụ thuộc</div>'}`;

  const openForm = (dep = null) => {
    const formBox = $('depFormBox');
    const vals = dep ? { ...dep, dob: dep.dob ? String(dep.dob).slice(0, 10) : '' } : { relationship: 'Con' };
    formBox.innerHTML = `<form id="fDep" class="pp-asset-form" novalidate>
      <div class="row2">${fieldsHTML(DEP_SPEC, vals, 'dp')}</div>
      <div class="actions"><button type="button" class="btn sm" id="dpCancel">Huỷ</button>
        <button type="submit" class="btn sm primary" id="dpSave">${dep ? 'Lưu' : 'Thêm'}</button></div>
    </form>`;
    const form = $('fDep');
    $('dpCancel').onclick = () => { formBox.innerHTML = ''; };
    form.onsubmit = (ev) => {
      ev.preventDefault();
      const o = readFields(DEP_SPEC, 'dp', form);
      if (!o.full_name) return toast('Cần nhập họ tên');
      submitting($('dpSave'), async () => {
        try {
          const res = dep ? await patch(`/api/employee-dependents/${dep.id}`, o) : await post(`/api/employees/${id}/dependents`, o);
          drawDependents(id, res.dependents, res.dependents_count);
          toast(dep ? 'Đã cập nhật người phụ thuộc' : 'Đã thêm người phụ thuộc');
        } catch (err) { failMsg(form, err, 'dp_'); }
      });
    };
  };

  if ($('depAddBtn')) $('depAddBtn').onclick = () => openForm();
  box.querySelectorAll('[data-dedit]').forEach((b) => {
    const dep = list.find((x) => String(x.id) === b.dataset.dedit);
    if (dep) b.onclick = () => openForm(dep);
  });
  box.querySelectorAll('[data-ddel]').forEach((b) => {
    b.onclick = () => {
      if (!b.dataset.armed) {
        b.dataset.armed = '1';
        b.textContent = 'Bấm lần nữa để xoá';
        setTimeout(() => { if (b.isConnected) { delete b.dataset.armed; b.textContent = 'Xoá'; } }, 4000);
        return;
      }
      submitting(b, async () => {
        try {
          const res = await del(`/api/employee-dependents/${b.dataset.ddel}`);
          drawDependents(id, res.dependents, res.dependents_count);
          toast('Đã xoá người phụ thuộc');
        } catch (err) { toast(err.message, 6000); }
      });
    };
  });
}

/** Hợp đồng hiện tại (bắt đầu muộn nhất, chưa lưu trữ) cho cột "Hợp đồng" của danh sách. */
function currentContractHTML(cons) {
  const c = [...cons].sort((a, b) => String(b.start_date || '').localeCompare(String(a.start_date || '')))[0];
  if (!c) return '<span class="meta">Chưa có</span>';
  const more = cons.length > 1 ? ` <span class="meta">(${cons.length})</span>` : '';
  return `${esc(CONTRACT_TYPES[c.type] || c.type)}${more}<div class="meta">${c.end_date ? '<span>đến</span> ' + esc(fmtDate(c.end_date)) : 'không thời hạn'}</div>`;
}

/** Mọi hợp đồng của một người (cả bản đã lưu trữ), mới nhất trước; thêm, mở, sửa ngay trong hồ sơ. */
function drawContracts(e, cons, ctx) {
  const box = $('eCons');
  if (!box) return;
  const back = () => openEmployee(e.id, ctx).then(() => $('eCons')?.scrollIntoView({ block: 'start' }));
  const list = [...cons].sort((a, b) => (a.deleted_at ? 1 : 0) - (b.deleted_at ? 1 : 0)
    || String(b.start_date || '').localeCompare(String(a.start_date || '')));
  const live = list.filter((c) => !c.deleted_at).length;
  box.innerHTML = `<div class="pp-sec-head">
      <h4 class="ppl-h">Hợp đồng (${live})</h4>
      <span class="spacer"></span>
      ${canCon('create') ? '<button type="button" class="btn sm" id="conAddBtn">Thêm hợp đồng</button>' : ''}
    </div>
    ${list.length ? `<div class="tbl-wrap"><table class="grid pp-tbl"><thead><tr>
      <th>Số HĐ</th><th>Loại</th><th>Thời hạn</th><th>Trạng thái</th>
    </tr></thead><tbody>${list.map((c) => `<tr data-cid="${esc(c.id)}" tabindex="0" class="${c.deleted_at ? 'pp-archived' : ''}">
      <td>${esc(c.contract_no || '—')}<div class="meta">${c.has_file ? 'Có file' : 'Chưa có file'}</div></td>
      <td>${esc(CONTRACT_TYPES[c.type] || c.type)}</td>
      <td class="nowrap">${esc(fmtDate(c.start_date)) || '—'}<div class="meta">${c.end_date ? '<span>đến</span> ' + esc(fmtDate(c.end_date)) : 'không thời hạn'}</div></td>
      <td>${c.deleted_at ? '<span class="tag">Đã lưu trữ</span>' : esc(CONTRACT_STATUS[c.status] || c.status)}</td>
    </tr>`).join('')}</tbody></table></div>` : '<div class="empty">Chưa có hợp đồng</div>'}`;
  if ($('conAddBtn')) $('conAddBtn').onclick = () => openNewContract(ctx, e, list.filter((c) => !c.deleted_at), back);
  box.querySelectorAll('tr[data-cid]').forEach((tr) => {
    const c = list.find((x) => x.id === tr.dataset.cid);
    const open = () => openContract(c, ctx, back);
    tr.onclick = open;
    tr.onkeydown = (ev) => { if (ev.key === 'Enter') open(); };
  });
}

/** Các mục chỉ đọc dưới form: onboarding, đánh giá thử việc (index.html:800-805). */
function employeeExtrasHTML(r) {
  let html = '';
  if (r.onboarding) {
    const { done, total } = r.onboarding;
    html += `<h4 class="ppl-h">Onboarding</h4>${total
      ? `<div class="bar"><i style="width:${Math.round((done / total) * 100)}%"></i></div><div class="meta">${done}/${total} việc xong</div>`
      : '<div class="empty">Chưa áp dụng mẫu onboarding</div>'}`;
  }
  if (r.reviews) {
    html += `<h4 class="ppl-h">Đánh giá thử việc (${r.reviews.length})</h4>
      ${r.reviews.map((v) => `<div class="meta">• ${esc(fmtDate(v.review_date))} — ${esc(v.total ?? '-')}/5 — ${esc(RESULT_LABEL[v.result] || 'chưa kết luận')}</div>`).join('')
        || '<div class="empty">Chưa có đánh giá</div>'}`;
  }
  return html;
}

/* =================== Hợp đồng =================== */

/** "Hợp đồng lao động": cảnh báo 30 ngày (chỉ HĐ Hiệu lực) + bảng đầy đủ cột. */
function contractsSectionHTML(contracts, employees = []) {
  const empMap = new Map(employees.map((e) => [e.id, e]));
  const rows = contracts.map((c) => {
    const rec = empMap.get(c.employee_id);
    const rel = c.employee;
    return {
      ...c,
      emp: rec?.full_name || rel?.full_name || '',
      empCode: rec?.employee_code || rel?.employee_code || '',
      empTitle: rec?.title || rel?.title || '',
      empDept: rec?.department || rel?.department || '',
    };
  });
  const left = (c) => dayDiff(c.end_date);
  const soon = rows.filter((c) => c.status === 'active' && c.end_date && left(c) >= 0 && left(c) <= 30);
  return `<div class="ppl-sec-head"><h2 class="sec">Hợp đồng lao động (${rows.length})</h2><span class="spacer"></span>
      ${xlsxBar('contracts', { module: 'contracts', importable: isHR() })}</div>
    ${soon.length ? `<div class="panel ppl-soon">
      <b>Sắp hết hạn trong 30 ngày (${soon.length})</b>
      ${soon.map((c) => `<div class="meta">• ${esc(c.emp)} — ${esc(CONTRACT_TYPES[c.type] || c.type)} hết hạn ${esc(fmtDate(c.end_date))} (còn ${left(c)} ngày)</div>`).join('')}</div>` : ''}
    ${rows.length ? `<div class="tbl-wrap"><table class="grid pp-con-tbl"><thead><tr>
      <th>Contract Number</th><th>Doc.Date</th><th>Doc.Name</th><th>Emp Code</th><th>Emp Name</th><th>Title</th><th>Department</th><th>Catogories</th><th>PIC</th><th>Doc.Seg</th><th>Contract Start</th><th>Contract End</th><th>Contract Sign</th><th>Contract Status</th><th>Contract Receive</th><th>Contract Title</th><th>Contract Dept</th><th>Amount</th><th></th></tr></thead>
      <tbody>${rows.map((c) => {
        const late = c.end_date && left(c) < 0;
        const near = c.end_date && left(c) >= 0 && left(c) <= 30;
        return `<tr data-con="${esc(c.id)}" tabindex="0">
          <td>${esc(c.contract_no)}</td>
          <td>${esc(fmtDate(c.doc_date))}</td>
          <td>${esc(c.doc_name)}</td>
          <td>${esc(c.empCode)}</td>
          <td><b>${esc(c.emp)}</b></td>
          <td>${esc(c.empTitle)}</td>
          <td>${esc(c.empDept)}</td>
          <td>${esc(c.category)}</td>
          <td>${esc(c.pic)}</td>
          <td>${esc(c.doc_seg)}</td>
          <td>${esc(fmtDate(c.start_date))}</td>
          <td>${c.end_date ? `<span class="tag ${late ? 'warn' : near ? 'soon' : ''}">${esc(fmtDate(c.end_date))}</span>` : '<span class="meta">không xác định</span>'}</td>
          <td>${esc(fmtDate(c.signed_date))}</td>
          <td>${esc(CONTRACT_STATUS[c.status] || c.status)}</td>
          <td>${esc(fmtDate(c.received_date))}</td>
          <td>${esc(c.contract_title)}</td>
          <td>${esc(c.contract_dept)}</td>
          <td>${money(c.base_salary)}</td>
          <td>${c.has_file ? `<a href="${esc(conFileUrl(c.id))}" target="_blank" rel="noopener" title="Mở file" onclick="event.stopPropagation()">File</a>` : ''}</td></tr>`;
      }).join('')}</tbody></table></div>`
      : '<div class="empty">Chưa có hợp đồng nào.</div>'}`;
}

/** Thêm hợp đồng; mở từ hồ sơ một người thì chọn sẵn người đó, ngày bắt đầu nối tiếp hợp đồng trước. */
function openNewContract(ctx, emp = null, prev = [], back = null) {
  const spec = conSpec(ctx.st.employees);
  const lastEnd = prev.map((c) => c.end_date).filter(Boolean).sort().pop();
  const start = lastEnd ? addDays(lastEnd, 1) : (prev.length ? today() : (emp?.start_date || today()));
  const init = { employee_id: emp?.id || '', type: prev.length ? 'xd_12' : 'thu_viec', status: 'active', start_date: start };
  const done = (msg, ms) => { closeAll(); toast(msg, ms); ctx.reload(); if (back) back(); };
  openModal(emp ? `Thêm hợp đồng — ${emp.full_name}` : 'Thêm hợp đồng', `<form id="fConNew" novalidate><div class="row2 pp-con-grid">${fieldsHTML(spec, init, 'm')}</div>
    <div class="field wide"><label for="m_conFile">File hợp đồng (tuỳ chọn)</label>
    <input type="file" id="m_conFile" accept="${CON_FILE_ACCEPT}"></div>
    <div class="actions"><button type="button" class="btn" id="mCancel">Huỷ</button><button class="btn primary" id="mSave">Lưu</button></div></form>`);
  $('mCancel').onclick = closeAll;
  $('fConNew').onsubmit = (ev) => {
    ev.preventDefault();
    const form = $('fConNew');
    const o = readFields(spec, 'm', form);
    if (!o.employee_id) return toast('Chọn nhân sự');
    const pick = $('m_conFile')?.files?.[0];
    if (pick && pick.size > MAX_DOC_BYTES) return toast('File quá 15MB', 5000);
    submitting($('mSave'), async () => {
      try {
        const res = await post('/api/contracts', o);
        const created = res.data;
        if (pick) {
          try {
            const fd = new FormData();
            fd.append('file', pick);
            await post(`/api/contracts/${created.id}/file`, fd);
            done('Đã thêm hợp đồng và file');
            return;
          } catch (upErr) {
            done('Đã thêm hợp đồng nhưng tải file lên thất bại: ' + (upErr.first('file') || upErr.message), 8000);
            return;
          }
        }
        done('Đã thêm hợp đồng');
      } catch (err) { failMsg(form, err, 'm_'); }
    });
  };
}

function contractFileBlockHTML(c, canEdit) {
  if (c.has_file) {
    return `<div class="ppl-con-file" id="cFileBox"><h4 class="ppl-h">File hợp đồng</h4>
      <div class="meta"><b>${esc(c.file_name)}</b></div>
      <div class="actions">
        <a class="btn sm" href="${esc(conFileUrl(c.id))}" target="_blank" rel="noopener">Mở</a>
        ${canEdit ? '<button type="button" class="btn sm" id="cFileReplace">Thay file</button><button type="button" class="btn sm danger" id="cFileDel">Xoá file</button>' : ''}
      </div></div>`;
  }
  if (canEdit) {
    return `<div class="ppl-con-file" id="cFileBox"><h4 class="ppl-h">File hợp đồng</h4>
      <div class="actions"><button type="button" class="btn sm" id="cFileUp">Tải file lên</button></div></div>`;
  }
  return '';
}

function wireContractFile(c, ctx, canEdit) {
  const refreshFile = async (next) => {
    Object.assign(c, next);
    const box = $('cFileBox');
    if (box) box.outerHTML = contractFileBlockHTML(c, canEdit);
    wireContractFile(c, ctx, canEdit);
    const i = ctx.st.contracts.findIndex((x) => x.id === c.id);
    if (i >= 0) ctx.st.contracts[i] = { ...ctx.st.contracts[i], ...next };
  };
  const pickAndUpload = (btn) => {
    const inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = CON_FILE_ACCEPT;
    inp.onchange = () => {
      const f = inp.files[0];
      if (!f) return;
      if (f.size > MAX_DOC_BYTES) return toast('File quá 15MB', 5000);
      const fd = new FormData();
      fd.append('file', f);
      submitting(btn, async () => {
        try {
          const res = await post(`/api/contracts/${c.id}/file`, fd);
          await refreshFile(res.data);
          toast('Đã tải lên ' + f.name);
        } catch (err) { toast(err.first('file') || err.message, 6000); }
      });
    };
    inp.click();
  };
  if ($('cFileUp')) $('cFileUp').onclick = () => pickAndUpload($('cFileUp'));
  if ($('cFileReplace')) $('cFileReplace').onclick = () => pickAndUpload($('cFileReplace'));
  if ($('cFileDel')) {
    $('cFileDel').onclick = async () => {
      if (!(await confirmBox('Xoá file', `Xoá file "${c.file_name}" khỏi hợp đồng này?`, { ok: 'Xoá', danger: true }))) return;
      submitting($('cFileDel'), async () => {
        try {
          const res = await del(`/api/contracts/${c.id}/file`);
          await refreshFile(res.data);
          toast('Đã xoá file');
        } catch (err) { toast(err.message, 6000); }
      });
    };
  }
}

function openContract(c, ctx, back = null) {
  if (!c) return;
  const spec = conSpec(ctx.st.employees);
  const archived = !!c.deleted_at;
  const canEdit = canCon('edit') && !archived;
  const name = c.employee?.full_name || ctx.empName(c.employee_id);
  const done = (msg) => { closeAll(); toast(msg); ctx.reload(); if (back) back(); };
  openDrawer('Hợp đồng — ' + name, `<form id="fCon" novalidate><div class="row2 pp-con-grid">${fieldsHTML(spec, c)}</div>
    ${contractFileBlockHTML(c, canEdit)}
    <div class="actions">${back ? '<button type="button" class="btn" id="cBack">Về hồ sơ</button>' : ''}
      ${archived
        ? (canCon('delete') ? '<button type="button" class="btn primary" id="cRestore">Khôi phục</button>' : '')
        : `${canCon('delete') ? '<button type="button" class="btn danger" id="cDel">Lưu trữ</button>' : ''}
      ${canEdit ? '<button class="btn primary" id="cSave">Lưu</button>' : ''}`}</div></form>`);
  if ($('cBack')) $('cBack').onclick = back;
  if ($('cRestore')) {
    $('cRestore').onclick = () => submitting($('cRestore'), async () => {
      try { await post(`/api/contracts/${c.id}/restore`); done('Đã khôi phục hợp đồng'); } catch (err) { toast(err.message, 6000); }
    });
  }
  wireContractFile(c, ctx, canEdit);
  const form = $('fCon');
  if (!canEdit) form.querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });
  form.onsubmit = (ev) => {
    ev.preventDefault();
    if (!canEdit) return;
    submitting($('cSave'), async () => {
      try {
        await patch(`/api/contracts/${c.id}`, readFields(spec, 'f', form));
        done('Đã lưu');
      } catch (err) { failMsg(form, err, 'f_'); }
    });
  };
  if ($('cDel')) {
    $('cDel').onclick = async () => {
      if (!(await confirmBox('Lưu trữ hợp đồng', `Cất hợp đồng ${c.contract_no || 'này'} của ${name} vào lưu trữ? Hợp đồng và file vẫn được giữ, khôi phục được trong hồ sơ nhân sự.`, { ok: 'Lưu trữ', danger: true }))) {
        return openContract(c, ctx, back);
      }
      try { await del(`/api/contracts/${c.id}`); done('Đã lưu trữ hợp đồng'); } catch (err) { toast(err.message, 6000); }
    };
  }
}

/* =================== Hồ sơ & giấy tờ (HR) =================== */

async function openEmployeeDocs(e) {
  let r;
  try {
    r = await get(`/api/employees/${e.id}/private`);
  } catch (err) {
    // Không đọc được thì không mở form, tránh lưu đè hồ sơ bằng ô trống (index.html:2034).
    return toast(`Không đọc được hồ sơ cá nhân: ${err.message} — chưa mở form để tránh ghi đè`, 8000);
  }
  const canSave = canEmp('edit');
  openDrawer('Hồ sơ & giấy tờ — ' + e.full_name, `
    ${canEmp('create') ? `<div class="pp-sec-head pp-smart-head">
      <button type="button" class="btn primary" id="docSmart">Tải giấy tờ lên, AI tự nhận diện</button>
      <button type="button" class="btn sm pp-help" id="smartHelpBtn" aria-expanded="false" aria-controls="smartHelpBox" title="Hướng dẫn">?</button>
    </div>
    <div id="smartHelpBox" class="pp-help-box hide">Chọn một hoặc nhiều file (PDF, ảnh, .docx). AI đoán loại giấy tờ và đọc thông tin như số CCCD, ngày sinh, địa chỉ. Xem lại từng thẻ rồi bấm Lưu: file vào đúng mục, các ô được chọn ghi vào hồ sơ. Ô đang có giá trị khác thì không tự chọn.</div>
    <div id="smartBox"></div>` : ''}
    <form id="fPriv" novalidate><div class="row2">${fieldsHTML(PRIVATE_SPEC, r.data || {}, 'pv')}</div>
    ${canSave ? '<div class="actions"><button class="btn primary" id="pvSave">Lưu hồ sơ</button></div>' : ''}</form>
    <div id="eDeps"></div>
    <div class="pp-sec-head">
      <h4 class="ppl-h" id="docHead">Giấy tờ đính kèm</h4>
      <button type="button" class="btn sm pp-help" id="docHelpBtn" aria-expanded="false" aria-controls="docHelpBox" title="Hướng dẫn">?</button>
    </div>
    <div id="docHelpBox" class="pp-help-box hide">Bấm "Tải lên" ở đúng loại giấy tờ. Khám sức khỏe định kỳ bắt buộc nhập năm. Các mục ghi "Chưa có file" là giấy tờ còn thiếu.</div>
    <div id="docList"></div>`);
  const form = $('fPriv');
  if (!canSave) form.querySelectorAll('input,select,textarea').forEach((el) => { el.disabled = true; });
  drawDocs(e, r.documents || []);
  get(`/api/employees/${e.id}/dependents`)
    .then((d) => drawDependents(e.id, d.dependents))
    .catch((err) => { if ($('eDeps')) $('eDeps').innerHTML = `<div class="empty">${esc(err.message)}</div>`; });

  if ($('smartHelpBtn')) {
    $('smartHelpBtn').onclick = () => {
      const hidden = $('smartHelpBox').classList.toggle('hide');
      $('smartHelpBtn').setAttribute('aria-expanded', String(!hidden));
    };
  }
  if ($('docSmart')) {
    $('docSmart').onclick = () => {
      const inp = document.createElement('input');
      inp.type = 'file';
      inp.multiple = true;
      inp.accept = '.pdf,.jpg,.jpeg,.png,.webp,.docx';
      inp.onchange = () => [...inp.files].forEach((f) => smartRead(e, f, canSave));
      inp.click();
    };
  }
  if ($('docHelpBtn') && $('docHelpBox')) {
    $('docHelpBtn').onclick = () => {
      const hidden = $('docHelpBox').classList.toggle('hide');
      $('docHelpBtn').setAttribute('aria-expanded', String(!hidden));
    };
  }

  form.onsubmit = (ev) => {
    ev.preventDefault();
    if (!canSave) return;
    submitting($('pvSave'), async () => {
      try {
        await put(`/api/employees/${e.id}/private`, readFields(PRIVATE_SPEC, 'pv', form));
        toast('Đã lưu hồ sơ cá nhân');
      } catch (err) { failMsg(form, err, 'pv_'); }
    });
  };

}

const SMART_LABEL = Object.fromEntries(PRIVATE_SPEC.map((f) => [f.k, f.label]));
let smartSeq = 0;
const sameName = (a, b) => String(a || '').normalize('NFC').toLowerCase().replace(/\s+/g, ' ').trim()
  === String(b || '').normalize('NFC').toLowerCase().replace(/\s+/g, ' ').trim();

/** Một file: AI đọc, hiện thẻ cho HR duyệt; Lưu = tải file vào đúng loại + ghi các ô đã chọn vào hồ sơ. */
async function smartRead(e, f, canSave) {
  const host = $('smartBox');
  if (!host) return;
  const n = ++smartSeq;
  const card = document.createElement('div');
  card.className = 'pp-smart';
  card.innerHTML = `<div class="pp-smart-h"><b>${esc(f.name)}</b><span class="meta">Đang đọc...</span></div>`;
  host.appendChild(card);
  if (f.size > MAX_DOC_BYTES) { card.querySelector('.meta').textContent = 'File quá 15MB'; return; }

  let s;
  try {
    const fd = new FormData();
    fd.append('file', f);
    s = (await post(`/api/employees/${e.id}/documents/read`, fd)).data;
  } catch (err) {
    card.innerHTML = `<div class="pp-smart-h"><b>${esc(f.name)}</b><span class="spacer"></span><button type="button" class="btn sm" data-x>Bỏ</button></div>
      <div class="msg err">${esc(err.first?.('file') || err.message)}</div>`;
    card.querySelector('[data-x]').onclick = () => card.remove();
    return;
  }
  if (!card.isConnected) return;

  const cur = (k) => $(`pv_${k}`)?.value?.trim() || '';
  const show = (k, v) => (k === 'dob' || k === 'id_issued_on' ? fmtDate(v) : v);
  const rows = Object.entries(s.fields || {}).filter(([k, v]) => $(`pv_${k}`) && cur(k) !== v);
  const nameOff = s.person_name && !sameName(s.person_name, e.full_name);
  card.innerHTML = `<div class="pp-smart-h"><b>${esc(f.name)}</b>
      ${nameOff ? `<span class="sch-dot warn" title="Tên trên giấy tờ khác tên hồ sơ">!</span><span class="meta">${esc(s.person_name)}</span>` : ''}</div>
    <div class="pp-smart-row">
      <div class="field"><label for="sm${n}_type">Loại giấy tờ</label><select id="sm${n}_type">${DOC_TYPES.map(([k, v]) => `<option value="${k}"${k === s.doc_type ? ' selected' : ''}>${esc(v)}</option>`).join('')}</select></div>
      <div class="field pp-smart-year"><label for="sm${n}_year">Năm</label><input type="number" id="sm${n}_year" min="1900" max="2100" value="${esc(s.year ?? '')}"></div>
      <div class="field"><label for="sm${n}_exp">Hạn hiệu lực</label><input type="date" id="sm${n}_exp" value="${esc(s.expires_on || '')}"></div>
    </div>
    ${rows.length && canSave ? `<table class="grid pp-tbl pp-smart-fields"><tbody>${rows.map(([k, v]) => `<tr>
      <td><input type="checkbox" id="sm${n}_f_${k}" data-k="${esc(k)}"${cur(k) ? '' : ' checked'}></td>
      <td><label for="sm${n}_f_${k}">${esc(SMART_LABEL[k] || k)}</label></td>
      <td><b>${esc(show(k, v))}</b>${cur(k) ? `<div class="meta"><span>Đang là</span> ${esc(show(k, cur(k)))}</div>` : ''}</td>
    </tr>`).join('')}</tbody></table>` : ''}
    <div class="actions"><button type="button" class="btn sm" data-x>Bỏ</button><button type="button" class="btn sm primary" data-ok>Lưu</button></div>`;
  card.querySelector('[data-x]').onclick = () => card.remove();
  const ok = card.querySelector('[data-ok]');
  ok.onclick = () => {
    const type = $(`sm${n}_type`).value;
    const year = $(`sm${n}_year`).value.trim();
    if (type === 'kham_suc_khoe' && !year) { toast('Cần nhập năm cho khám sức khỏe định kỳ'); $(`sm${n}_year`).focus(); return; }
    submitting(ok, async () => {
      try {
        const fd = new FormData();
        fd.append('file', f);
        fd.append('doc_type', type);
        if (year) fd.append('year', year);
        if ($(`sm${n}_exp`).value) fd.append('expires_on', $(`sm${n}_exp`).value);
        const res = await post(`/api/employees/${e.id}/documents`, fd);
        drawDocs(e, res.documents);
        const picked = [...card.querySelectorAll('input[data-k]:checked')].map((c) => c.dataset.k);
        const form = $('fPriv');
        if (picked.length && form) {
          picked.forEach((k) => { const el = $(`pv_${k}`); el.value = s.fields[k]; el.classList.add('pp-filled'); });
          await put(`/api/employees/${e.id}/private`, readFields(PRIVATE_SPEC, 'pv', form));
        }
        card.remove();
        toast(picked.length ? `Đã lưu ${f.name} và ${picked.length} ô hồ sơ` : `Đã lưu ${f.name}`, 4000);
      } catch (err) {
        toast('Lưu lỗi: ' + (err.first?.('year') || err.first?.('file') || err.message), 6000);
      }
    });
  };
}

/** Ô tải lên ngay trong thẻ của loại giấy tờ: năm (bắt buộc với khám định kỳ), hạn hiệu lực, rồi chọn file. */
function openDocUpload(e, type, list) {
  list.querySelectorAll('[data-upbox]').forEach((x) => { x.innerHTML = ''; });
  const slot = list.querySelector(`[data-upbox="${CSS.escape(type)}"]`);
  if (!slot) return;
  const needYear = type === 'kham_suc_khoe';
  slot.innerHTML = `<div class="pp-doc-upform">
    <div class="field"><label for="docYear">${needYear ? 'Năm *' : 'Năm'}</label><input type="number" id="docYear" min="1900" max="2100" step="1"></div>
    <div class="field"><label for="docExp">Hạn hiệu lực</label><input type="date" id="docExp"></div>
    <button type="button" class="btn sm" id="docCancel">Huỷ</button>
    <button type="button" class="btn sm primary" id="docPick">Chọn file</button>
  </div>`;
  (needYear ? $('docYear') : $('docPick')).focus();
  $('docCancel').onclick = () => { slot.innerHTML = ''; };
  $('docPick').onclick = () => {
    const year = $('docYear').value.trim();
    if (needYear && !year) {
      toast('Cần nhập năm cho khám sức khỏe định kỳ');
      $('docYear').focus();
      return;
    }
    const inp = document.createElement('input');
    inp.type = 'file';
    inp.onchange = () => {
      const f = inp.files[0];
      if (!f) return;
      if (f.size > MAX_DOC_BYTES) return toast('File quá 15MB', 5000);
      const fd = new FormData();
      fd.append('file', f);
      fd.append('doc_type', type);
      if (year) fd.append('year', year);
      if ($('docExp').value) fd.append('expires_on', $('docExp').value);
      submitting($('docPick'), async () => {
        try {
          const res = await post(`/api/employees/${e.id}/documents`, fd);
          drawDocs(e, res.documents);
          toast('Đã tải lên ' + f.name);
        } catch (err) {
          toast('Upload lỗi: ' + (err.first('year') || err.first('expires_on') || err.first('file') || err.first('doc_type') || err.message), 6000);
        }
      });
    };
    inp.click();
  };
}

/** Danh sách giấy tờ — gom theo DOC_TYPES, không đụng form hồ sơ (giữ chỗ đang sửa chưa lưu). */
function drawDocs(e, docs) {
  const box = $('docList');
  if (!box) return;
  const list = Array.isArray(docs) ? docs : [];
  $('docHead').textContent = `Giấy tờ đính kèm (${list.length})`;
  const label = (t) => DOC_TYPES.find((x) => x[0] === t)?.[1] || t || 'Khác';
  const canDel = canEmp('delete');
  const canUp = canEmp('create');

  const byType = new Map(DOC_TYPES.map(([k]) => [k, []]));
  const extraTypes = [];
  for (const d of list) {
    if (!byType.has(d.doc_type)) {
      byType.set(d.doc_type, []);
      extraTypes.push([d.doc_type, d.doc_type || 'Khác']);
    }
    byType.get(d.doc_type).push(d);
  }
  const sortDocs = (items) => [...items].sort((a, b) => {
    const hasA = a.year != null && a.year !== '';
    const hasB = b.year != null && b.year !== '';
    if (hasA !== hasB) return hasB ? 1 : -1;
    if (hasA && hasB && Number(b.year) !== Number(a.year)) return Number(b.year) - Number(a.year);
    const at = a.uploaded_at ? Date.parse(String(a.uploaded_at).replace(' ', 'T')) || 0 : 0;
    const bt = b.uploaded_at ? Date.parse(String(b.uploaded_at).replace(' ', 'T')) || 0 : 0;
    if (bt !== at) return bt - at;
    return String(b.id || '').localeCompare(String(a.id || ''));
  });

  const groups = [...DOC_TYPES, ...extraTypes];
  box.innerHTML = groups.map(([key, grpLabel]) => {
    const items = sortDocs(byType.get(key) || []);
    const miss = items.length === 0;
    return `<div class="pp-doc-grp${miss && key !== 'khac' ? ' pp-doc-miss' : ''}">
      <div class="pp-doc-grp-h"><b>${esc(grpLabel)}</b><span class="meta">${items.length}</span>
        ${canUp ? `<button type="button" class="btn sm" data-docup="${esc(key)}">Tải lên</button>` : ''}</div>
      <div class="pp-doc-up" data-upbox="${esc(key)}"></div>
      ${miss
        ? '<div class="ppl-doc pp-doc pp-doc--empty">Chưa có file</div>'
        : items.map((x) => `<div class="ppl-doc pp-doc">
            ${x.year != null && x.year !== '' ? `<span class="tag">${esc(x.year)}</span>` : ''}
            <div class="ppl-doc-name"><b>${esc(x.file_name)}</b><div class="meta">${esc(fmtDate(x.uploaded_at))}${x.expires_on ? ' · hạn ' + esc(fmtDate(x.expires_on)) : ''}</div></div>
            <button type="button" class="btn sm" data-doc="${esc(x.id)}">Mở</button>
            ${canDel ? `<button type="button" class="btn sm danger" data-docdel="${esc(x.id)}">Xoá</button>` : ''}
          </div>`).join('')}
    </div>`;
  }).join('');

  box.querySelectorAll('[data-docup]').forEach((b) => { b.onclick = () => openDocUpload(e, b.dataset.docup, box); });
  box.querySelectorAll('[data-doc]').forEach((b) => {
    const x = list.find((d) => String(d.id) === b.dataset.doc);
    if (x) b.onclick = () => openFileViewer({ url: `/api/employee-documents/${x.id}/file`, filename: x.file_name, title: `${label(x.doc_type)} — ${e.full_name}` });
  });
  // Xác nhận ngay trên nút (bấm lần hai), để không đóng drawer và mất chỗ đang sửa ở form hồ sơ.
  box.querySelectorAll('[data-docdel]').forEach((b) => {
    b.onclick = () => {
      if (!b.dataset.armed) {
        b.dataset.armed = '1';
        b.textContent = 'Bấm lần nữa để xoá';
        setTimeout(() => { if (b.isConnected) { delete b.dataset.armed; b.textContent = 'Xoá'; } }, 4000);
        return;
      }
      submitting(b, async () => {
        try {
          const res = await del(`/api/employee-documents/${b.dataset.docdel}`);
          drawDocs(e, res.documents);
          toast(res.message || 'Đã xoá', res.message === 'Đã xoá' ? 2800 : 7000);
        } catch (err) { toast(err.message, 6000); }
      });
    };
  });
}
