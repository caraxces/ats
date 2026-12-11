/*
 * Kết nối Google của người đang đăng nhập (Calendar, Gmail, Sheets). Dùng chung cho Tài khoản, Lịch hẹn, Nghỉ phép.
 *   const g = await googleStatus();      // { configured, connected, google_email, features: [{key,label,granted}] }
 *   hasGoogle(g, 'calendar')             // đã cấp quyền tính năng này chưa
 *   connectGoogle(['calendar','gmail'])  // chuyển sang Google, xong quay lại trang hiện tại
 */
import { del, get } from './api.js';
import { confirmBox, esc, fmtDateTime, toast } from './dom.js';

let cache = null;

export async function googleStatus({ fresh = false } = {}) {
  if (!cache || fresh) cache = (await get('/api/google')).data;
  return cache;
}

export const hasGoogle = (g, feature) => !!g?.connected && !!g.features.find((f) => f.key === feature)?.granted;

export function connectGoogle(features = ['calendar', 'freebusy', 'gmail'], returnPath = location.pathname) {
  location.href = `/google/connect?features=${encodeURIComponent(features.join(','))}&return=${encodeURIComponent(returnPath)}`;
}

/** Đọc ?google=connected|error|not_configured sau khi Google trả về, báo cho người dùng rồi xoá khỏi URL. */
export function consumeGoogleReturn() {
  const p = new URLSearchParams(location.search);
  const status = p.get('google');
  if (!status) return null;
  const reason = p.get('reason') || '';
  p.delete('google');
  p.delete('reason');
  history.replaceState({}, '', location.pathname + (p.toString() ? `?${p}` : ''));
  cache = null;
  if (status === 'connected') toast('Đã kết nối Google');
  else if (status === 'not_configured') toast('Hệ thống chưa cấu hình Google (GOOGLE_CLIENT_ID). Báo quản trị.', 7000);
  else toast(`Kết nối Google không thành công: ${reason}`, 8000);
  return status;
}

/** Khung "Kết nối Google" trên trang Tài khoản. */
export async function renderGooglePanel(host) {
  let g;
  try { g = await googleStatus({ fresh: true }); } catch (e) { host.innerHTML = `<div class="msg err">${esc(e.message)}</div>`; return; }
  if (!g.configured) {
    host.innerHTML = '<p class="meta">Hệ thống chưa được cấu hình kết nối Google. Quản trị cần thêm GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET.</p>';
    return;
  }
  const list = g.features.map((f) => `<li>${f.granted ? '<span class="tag ok">Đã cấp</span>' : '<span class="tag">Chưa cấp</span>'} ${esc(f.label)}</li>`).join('');
  host.innerHTML = g.connected
    ? `<p class="meta"><span class="tag ok">Đã kết nối</span> <b>${esc(g.google_email)}</b> · từ ${esc(fmtDateTime(g.connected_at))}
         ${g.last_used_at ? ` · dùng gần nhất ${esc(fmtDateTime(g.last_used_at))}` : ''}</p>
       ${g.error ? `<div class="msg err">${esc(g.error)}</div>` : ''}
       <ul class="gperm">${list}</ul>
       <div class="row-actions"><button class="btn" id="gMore">Cấp thêm / kết nối lại</button>
       <button class="btn danger" id="gOff">Ngắt kết nối</button></div>`
    : `<p class="meta">Kết nối tài khoản Google công ty để đặt lịch hẹn trên Google Calendar (kèm link Meet, Google tự gửi lời mời)
         và gửi thư từ Gmail của bạn. Hệ thống không đọc hộp thư hay lịch riêng của bạn.</p>
       <ul class="gperm">${list}</ul>
       <button class="btn primary" id="gOn">Kết nối Google</button>`;
  host.querySelector('#gOn')?.addEventListener('click', () => connectGoogle());
  host.querySelector('#gMore')?.addEventListener('click', () => connectGoogle(['calendar', 'freebusy', 'gmail']));
  host.querySelector('#gOff')?.addEventListener('click', async () => {
    if (!(await confirmBox('Ngắt kết nối Google', 'Hệ thống sẽ không tạo lịch hay gửi thư thay bạn nữa. Lịch đã tạo vẫn giữ nguyên trên Google Calendar.', { ok: 'Ngắt kết nối', danger: true }))) return;
    try { await del('/api/google'); cache = null; toast('Đã ngắt kết nối Google'); renderGooglePanel(host); } catch (e) { toast(e.message, 6000); }
  });
}
