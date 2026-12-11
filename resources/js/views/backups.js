/* Sao lưu (tab trong Phân quyền) — chuyển từ renderBackupPanel của app cũ (index.html:2184-2224). */
import { get, post } from '../core/api.js';
import { ymd } from '../core/dates.js';
import { $, esc, fmtDateTime, submitting, toast } from '../core/dom.js';
import { downloadFile } from '../core/fileviewer.js';
import { isHR, perm } from '../core/session.js';

export const READY = true;

const fileName = (b) => `hdrc-backup-${ymd(new Date(b.taken_at))}.json`;

export async function renderBackupsTab(host, toolbar) {
  if (!isHR()) {
    host.innerHTML = '<div class="empty">Chỉ HR / Quản trị làm việc với bản sao lưu.</div>';
    return;
  }
  toolbar.innerHTML = `<span class="spacer"></span>
    ${perm('backups', 'create') ? '<button class="btn" id="bkNow">Sao lưu ngay</button>' : ''}
    <button class="btn primary" id="bkDown" disabled>Tải bản mới nhất (.json)</button>`;

  let rows = [];
  const draw = (error = '') => {
    host.innerHTML = `
      <div class="panel">
        <div class="meta">Hệ thống tự chụp toàn bộ dữ liệu mỗi ngày lúc 2h10 sáng và giữ 31 bản gần nhất (mỗi ngày trong tháng một bản).
        Bấm "Tải về" để giữ thêm một bản ngoài hệ thống — nên làm mỗi tháng một lần. Bản sao lưu không chứa mật khẩu và mã 2FA.</div>
      </div>
      <div style="margin-top:14px">${error ? `<div class="empty">${esc(error)}</div>` : rows.length ? `<table class="grid backup-grid">
        <thead><tr><th>Ngày (ô)</th><th>Thời điểm</th><th>Tổng số dòng</th><th>Nhân sự</th><th>Ứng viên</th><th>Hợp đồng</th><th>Dung lượng</th><th>Người chụp</th><th></th></tr></thead>
        <tbody>${rows.map((b) => `<tr>
          <td>${esc(b.slot)}</td><td>${esc(fmtDateTime(b.taken_at))}</td><td>${esc(b.total_rows)}</td>
          <td>${esc(b.row_counts?.employees ?? 0)}</td><td>${esc(b.row_counts?.candidates ?? 0)}</td><td>${esc(b.row_counts?.contracts ?? 0)}</td>
          <td>${esc(b.size_kb)} KB</td><td>${esc(b.taken_by || 'Tự động')}</td>
          <td><button type="button" class="btn sm" data-bk="${esc(b.slot)}">Tải về</button></td></tr>`).join('')}</tbody></table>`
        : '<div class="empty">Chưa có bản sao lưu nào — bấm "Sao lưu ngay".</div>'}</div>`;
    if ($('bkDown')) $('bkDown').disabled = !rows.length;
    host.querySelectorAll('[data-bk]').forEach((btn) => {
      btn.onclick = () => download(rows.find((b) => String(b.slot) === btn.dataset.bk), btn);
    });
  };
  const download = (b, btn) => submitting(btn, async () => {
    try { await downloadFile(`/api/backups/${b.slot}/download`, fileName(b)); } catch (err) { toast('Lỗi tải: ' + err.message, 6000); }
  });
  const reload = async () => {
    try {
      const data = (await get('/api/backups')).data;
      if (!host.isConnected) return; // đã chuyển tab trong lúc chờ
      rows = data;
      draw();
    } catch (err) {
      if (host.isConnected) draw(err.message);
    }
  };

  if ($('bkNow')) {
    $('bkNow').onclick = () => submitting($('bkNow'), async () => {
      try {
        const r = (await post('/api/backups')).data;
        const total = Object.values(r.row_counts || {}).reduce((a, n) => a + Number(n), 0);
        toast(`Đã sao lưu ${total} dòng (${r.size_kb} KB)`);
        await reload();
      } catch (err) { toast('Lỗi sao lưu: ' + err.message, 6000); }
    });
  }
  $('bkDown').onclick = () => rows.length && download(rows[0], $('bkDown'));

  host.innerHTML = '<p class="empty">Đang tải...</p>';
  await reload();
}
