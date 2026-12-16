// Noibat 메신저 웹 화면. 모든 요청은 /ws 소켓의 JSON 메시지로 한다(형식은 server.py 머리말).
// 화면에 넣는 글은 모두 textContent로 넣는다(서버·다른 사람이 보낸 값을 HTML로 해석하지 않음).
"use strict";

const $ = (s) => document.querySelector(s);
const SVGNS = "http://www.w3.org/2000/svg";
const TZ = "Asia/Seoul"; // 서버는 UTC로 주고, 화면은 팀 기준인 한국 시간으로 보여 준다
const fmtTime = new Intl.DateTimeFormat("ko-KR", { timeZone: TZ, hour: "numeric", minute: "2-digit" });
const fmtDay = new Intl.DateTimeFormat("ko-KR", { timeZone: TZ, year: "numeric", month: "long", day: "numeric", weekday: "long" });
const fmtKey = new Intl.DateTimeFormat("en-CA", { timeZone: TZ, year: "numeric", month: "2-digit", day: "2-digit" });
const fmtFull = new Intl.DateTimeFormat("ko-KR", { timeZone: TZ, dateStyle: "long", timeStyle: "medium" });
const ROLE = { owner: "소유자", admin: "관리자", user: "일반" };
const STATUS = { pending: "승인 대기", active: "이용 중", disabled: "이용 정지" };
const GROUP_MS = 5 * 60 * 1000;

const state = { ws: null, seq: 0, waiting: new Map(), me: null, rooms: [], users: [],
                current: null, msgs: [], hasMore: false, kicked: false, membersOpen: false };

// ---------------------------------------------------------------- 작은 도구
function el(tag, cls, text) {
  const e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text != null) e.textContent = text;
  return e;
}

function icon(name) {
  const s = document.createElementNS(SVGNS, "svg");
  s.setAttribute("class", "ic");
  s.setAttribute("aria-hidden", "true");
  const u = document.createElementNS(SVGNS, "use");
  u.setAttribute("href", "#i-" + name);
  s.append(u);
  return s;
}

function hue(text) {
  let h = 7;
  for (const c of text) h = (h * 31 + c.codePointAt(0)) % 360;
  return h;
}

function avatar(name, size) {
  const t = (name || "?").trim() || "?";
  const a = el("span", "av" + (size ? " " + size : ""), Array.from(t)[0].toUpperCase());
  a.style.setProperty("--h", String(hue(t)));
  a.setAttribute("aria-hidden", "true");
  return a;
}

function toast(text, kind) {
  const t = el("div", "toast" + (kind ? " " + kind : ""), text);
  $("#toasts").append(t);
  setTimeout(() => t.classList.add("out"), 3600);
  setTimeout(() => t.remove(), 4000);
}

const roomOf = (code) => state.rooms.find((r) => r.room === code);
const roomIcon = (r) => (r.room === "soc" ? "shield" : r.type === "private" ? "lock" : "hash");
const roomName = (r) => r.name || r.room;

// ---------------------------------------------------------------- 소켓
function connect() {
  return new Promise((resolve, reject) => {
    const proto = location.protocol === "https:" ? "wss:" : "ws:";
    const ws = new WebSocket(`${proto}//${location.host}/ws`);
    state.ws = ws;
    ws.onopen = () => { setConn(true); resolve(); };
    ws.onerror = () => reject(new Error("서버에 연결할 수 없습니다. 잠시 후 다시 시도해 주세요."));
    ws.onmessage = (ev) => onFrame(JSON.parse(ev.data));
    ws.onclose = () => {
      if (ws !== state.ws) return;  // 이미 새 소켓으로 바뀐 옛 소켓
      for (const { fail } of state.waiting.values()) fail({ error: "closed", message: "서버와 연결이 끊어졌습니다." });
      state.waiting.clear();
      if (state.me && !state.kicked) {
        setConn(false);
        scheduleReconnect(2000);
      }
    };
  });
}

// 다시 연결은 한 번에 하나만 예약한다(onclose와 실패 처리가 겹쳐 시도가 불어나지 않게).
let reconnectTimer = null;
function scheduleReconnect(ms) {
  if (reconnectTimer) return;
  reconnectTimer = setTimeout(() => { reconnectTimer = null; reconnect(); }, ms);
}

async function reconnect() {
  if (!state.me || state.kicked) return;
  try {
    await connect();
  } catch {
    scheduleReconnect(3000);  // 서버에 닿지 않음: 잠시 뒤 다시
    return;
  }
  try {
    await resume();
  } catch (e) {
    if (e && e.error === "closed") { scheduleReconnect(3000); return; }  // 그새 다시 끊김
    // 서버가 다시 켜져 세션이 없어졌거나(bad_token) 계정이 정지됨: 다시 시도해도 같은 답이므로
    // 같은 토큰으로 계속 붙지 않고 로그인 화면으로 돌아간다. 소켓은 로그인에 그대로 쓴다.
    setConn(true);
    logoutLocal("로그인이 만료되었습니다. 다시 로그인해 주세요.");
  }
}

function setConn(ok) {
  $("#conn-banner").hidden = ok || !state.me;
  $("#side").classList.toggle("offline", !ok);
  $("#conn-text").textContent = ok ? "연결됨" : "다시 연결하는 중…";
}

function call(type, payload = {}) {
  return new Promise((ok, fail) => {
    if (!state.ws || state.ws.readyState !== WebSocket.OPEN) {
      fail({ error: "closed", message: "서버에 연결되어 있지 않습니다. 잠시 후 다시 시도해 주세요." });
      return;
    }
    const id = ++state.seq;
    state.waiting.set(id, { ok, fail });
    state.ws.send(JSON.stringify({ type, id, ...payload }));
  });
}

function onFrame(f) {
  if ("re" in f && state.waiting.has(f.re)) {
    const w = state.waiting.get(f.re);
    state.waiting.delete(f.re);
    f.ok ? w.ok(f.data) : w.fail(f);
    return;
  }
  switch (f.type) {
    case "message": onMessage(f.message); break;
    case "rooms_changed": loadRooms().catch(() => {}); loadUsers().catch(() => {}); break;
    case "users_changed": loadUsers().catch(() => {}); if ($("#admin-wrap")) loadAdmin().catch(() => {}); break;
    case "me": state.me = f.user; showMe(); break;
    case "kicked": state.kicked = true; logoutLocal("계정 이용이 정지되었거나 로그인이 만료되었습니다. 다시 로그인해 주세요."); break;
  }
}

async function ensureSocket() {
  if (!state.ws || state.ws.readyState !== WebSocket.OPEN) await connect();
}

// ---------------------------------------------------------------- 로그인
async function resume() {
  const token = sessionStorage.getItem("token");
  if (!token) throw new Error("no token");
  await enterMain(await call("resume", { token }));
}

async function enterMain(data) {
  sessionStorage.setItem("token", data.token);
  state.me = data.user;
  state.kicked = false;
  $("#auth").hidden = true;
  $("#main").hidden = false;
  setConn(true);
  showMe();
  await Promise.all([loadRooms(), loadUsers()]);
  const start = roomOf(state.current) ? state.current : state.rooms[0] && state.rooms[0].room;
  if (start) await openRoom(start);
  else clearRoom();
}

function showMe() {
  const m = state.me;
  $("#me-avatar").replaceChildren(avatar(m.display_name, "sm"));
  $("#me-name").textContent = m.display_name;
  $("#me-role").textContent = `@${m.username} · ${ROLE[m.role] || m.role}`;
  $("#admin-btn").hidden = !(m.role === "owner" || m.role === "admin");
}

function logoutLocal(text) {
  sessionStorage.removeItem("token");
  state.me = null;
  state.current = null;
  state.msgs = [];
  closeModal();
  $("#main").hidden = true;
  $("#auth").hidden = false;
  document.title = "Noibat 메신저";
  setAuthMsg(text || "", false);
}

function setAuthMsg(text, good) {
  const n = $("#auth-msg");
  n.textContent = text;
  n.className = good ? "note good" : "note";
}

function showTab(tab) {
  document.querySelectorAll(".seg button").forEach((b) => {
    const on = b.dataset.tab === tab;
    b.classList.toggle("on", on);
    b.setAttribute("aria-selected", String(on));
  });
  $("#login-form").hidden = tab !== "login";
  $("#signup-form").hidden = tab !== "signup";
  $("#auth-title").textContent = tab === "login" ? "팀 메신저 로그인" : "팀 메신저 회원가입";
  $("#auth-sub").textContent = tab === "login" ? "아이디와 비밀번호를 입력해 주세요." : "가입 신청 후 관리자가 승인하면 이용할 수 있습니다.";
  setAuthMsg("", false);
}

// ---------------------------------------------------------------- 방과 사람 목록
async function loadRooms() {
  const data = await call("rooms");
  state.rooms = data.rooms;
  renderSidebar();
  const cur = roomOf(state.current);
  if (state.current && !cur) clearRoom();
  else if (cur) renderHead(cur);
}

async function loadUsers() {
  const data = await call("users");
  state.users = data.users;
  const pending = data.users.filter((u) => u.status === "pending").length;
  const badge = $("#pending-badge");
  badge.hidden = pending === 0;
  badge.textContent = String(pending);
  renderSidebar();
  const cur = roomOf(state.current);
  if (cur) renderHead(cur);
}

function navItem({ ic, av, label, tag, unread, active, onClick }) {
  const li = el("li");
  const b = el("button", "nav-item" + (active ? " on" : "") + (unread ? " unread" : ""));
  b.type = "button";
  b.append(ic ? icon(ic) : avatar(av, "xs"), el("span", "nav-label", label));
  if (tag) b.append(el("span", "nav-tag", tag));
  if (unread) b.append(el("span", "badge", unread > 99 ? "99+" : String(unread)));
  if (active) b.setAttribute("aria-current", "page");
  b.onclick = () => { closeSide(); onClick(); };
  li.append(b);
  return li;
}

function renderSidebar() {
  if (!state.me) return;
  const rl = $("#room-list");
  rl.replaceChildren(...state.rooms.filter((r) => r.type !== "dm").map((r) => navItem({
    ic: roomIcon(r), label: roomName(r), unread: r.unread, active: r.room === state.current,
    onClick: () => openRoom(r.room) })));

  const dl = $("#dm-list");
  const items = [];
  const shown = new Set();
  for (const u of state.users) {
    if (u.username === state.me.username || (u.status && u.status !== "active")) continue;
    const r = state.rooms.find((x) => x.type === "dm" && x.peer === u.username);
    if (r) shown.add(r.room);
    items.push(navItem({ av: u.display_name, label: u.display_name, tag: u.role === "user" ? "" : ROLE[u.role] || u.role,
      unread: r ? r.unread : 0, active: !!r && r.room === state.current, onClick: () => openDm(u.username) }));
  }
  for (const r of state.rooms) {
    if (r.type === "dm" && !shown.has(r.room)) {
      items.push(navItem({ av: r.name, label: r.name, unread: r.unread, active: r.room === state.current,
        onClick: () => openRoom(r.room) }));
    }
  }
  if (!items.length) items.push(el("li", "nav-empty", "대화할 수 있는 팀원이 아직 없습니다"));
  dl.replaceChildren(...items);

  const total = state.rooms.reduce((n, r) => n + (r.unread || 0), 0);
  document.title = total ? `(${total}) Noibat 메신저` : "Noibat 메신저";
}

async function openDm(username) {
  try {
    const d = await call("dm_open", { username });
    if (!roomOf(d.room)) await loadRooms();
    await openRoom(d.room);
  } catch (e) { toast(e.message, "error"); }
}

// ---------------------------------------------------------------- 방 화면
function renderHead(r) {
  const t = $("#room-title");
  t.replaceChildren(r.type === "dm" ? avatar(r.name, "sm") : icon(roomIcon(r)), el("span", null, roomName(r)));
  $("#room-sub").textContent =
    r.type === "dm" ? "1:1 대화"
    : r.type === "private" ? "초대된 사람만 참여하는 비공개 채팅방"
    : r.room === "soc" ? "관제 담당자 전용 채팅방"
    : "팀원 모두가 참여하는 채팅방";
  $("#room-actions").hidden = false;
  $("#members-count").textContent = String(r.members.length);
  const priv = r.type === "private";
  $("#invite-btn").hidden = !priv;
  $("#leave-btn").hidden = !priv;
  renderMembers(r);
}

function renderMembers(r) {
  const roles = new Map(state.users.map((u) => [u.username, u.role]));
  $("#member-list").replaceChildren(...r.members.map((m) => {
    const li = el("li");
    li.append(avatar(m.display_name, "sm"), el("span", "m-name", m.display_name));
    const role = roles.get(m.username);
    const tag = m.username === state.me.username ? "나" : role && role !== "user" ? ROLE[role] || role : "";
    if (tag) li.append(el("span", "m-tag", tag));
    return li;
  }));
  $("#members-panel").hidden = !state.membersOpen;
  $("#members-btn").setAttribute("aria-pressed", String(state.membersOpen));
}

function clearRoom() {
  state.current = null;
  state.msgs = [];
  $("#room-title").textContent = "채팅방을 선택해 주세요";
  $("#room-sub").textContent = "";
  $("#room-actions").hidden = true;
  $("#send-form").hidden = true;
  $("#members-panel").hidden = true;
  const e = el("div", "empty");
  e.append(icon("chat"), el("b", null, "채팅방을 선택해 주세요"),
    el("p", null, "왼쪽 목록에서 채팅방이나 대화 상대를 선택하면 대화가 열립니다."));
  $("#messages").replaceChildren(e);
  renderSidebar();
}

async function openRoom(code) {
  const r = roomOf(code);
  if (!r) return;
  state.current = code;
  state.msgs = [];
  state.hasMore = false;
  renderHead(r);
  renderSidebar();
  $("#send-form").hidden = false;
  $("#messages").replaceChildren();
  try {
    // 건수는 적지 않는다. 한 번에 몇 건을 줄지는 서버가 정한다(MSG_HISTORY_MAX)
    const data = await call("history", { room: code });
    if (state.current !== code) return;
    state.msgs = data.messages;
    state.hasMore = data.has_more;
    renderMessages("bottom");
    await markRead();
  } catch (e) { toast(e.message, "error"); }
  if (window.matchMedia("(min-width: 761px)").matches) $("#composer-input").focus();
}

async function loadOlder() {
  if (!state.current || !state.msgs.length) return;
  const code = state.current;
  try {
    const data = await call("history", { room: code, before: state.msgs[0].id });
    if (state.current !== code) return;
    state.msgs = data.messages.concat(state.msgs);
    state.hasMore = data.has_more;
    renderMessages("prepend");
  } catch (e) { toast(e.message, "error"); }
}

function roomIntro(r) {
  const d = el("div", "intro");
  const big = el("div", "big");
  big.append(r.type === "dm" ? avatar(r.name, "lg") : icon(roomIcon(r)));
  const text =
    r.type === "dm" ? `${r.name} 님과 나누는 1:1 대화입니다. 두 사람만 볼 수 있습니다.`
    : r.room === "general" ? "팀원 모두가 참여하는 채팅방입니다. 공지나 업무 이야기를 자유롭게 나눠 보세요."
    : r.room === "soc" ? "관제 담당자만 참여하는 채팅방입니다. 대응 엔진이 보내는 알림도 이곳에서 확인할 수 있습니다."
    : r.members.length > 1 ? "초대된 사람만 참여할 수 있는 비공개 채팅방입니다."
    : "초대된 사람만 참여할 수 있는 비공개 채팅방입니다. 오른쪽 위의 초대 버튼으로 팀원을 초대해 보세요.";
  d.append(big, el("h3", null, r.type === "dm" ? r.name : roomName(r)), el("p", null, text));
  return d;
}

function messageRow(m, d, cont) {
  const row = el("div", "msg" + (cont ? " cont" : "") + (m.kind === "alert" ? " alert" : ""));
  row.title = fmtFull.format(d);
  const gut = el("div", "gut");
  if (cont) {
    const t = el("time", "t-hover", fmtTime.format(d));
    t.dateTime = m.ts;
    gut.append(t);
  } else if (m.kind === "alert") {
    const a = el("span", "av bot");
    a.append(icon("bolt"));
    gut.append(a);
  } else {
    gut.append(avatar(m.sender));
  }
  const main = el("div", "mbody");
  if (!cont) {
    const h = el("div", "mhead");
    h.append(el("span", "who", m.sender));
    if (m.kind === "alert") h.append(el("span", "app-tag", "알림"));
    const t = el("time", "when", fmtTime.format(d));
    t.dateTime = m.ts;
    h.append(t);
    main.append(h);
  }
  main.append(el("div", "text", m.body));
  row.append(gut, main);
  return row;
}

function dayLabel(d, key) {
  const now = Date.now();
  if (key === fmtKey.format(now)) return "오늘";
  if (key === fmtKey.format(now - 86400000)) return "어제";
  return fmtDay.format(d);
}

function renderMessages(mode) {
  const box = $("#messages");
  const prevH = box.scrollHeight;
  const prevTop = box.scrollTop;
  const atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
  const frag = document.createDocumentFragment();
  const r = roomOf(state.current);
  if (state.hasMore) {
    const b = el("button", "more", "이전 메시지 더 보기");
    b.type = "button";
    b.onclick = loadOlder;
    frag.append(b);
  } else if (r) {
    frag.append(roomIntro(r));
  }
  let prev = null;
  let prevKey = null;
  for (const m of state.msgs) {
    const d = new Date(m.ts);
    const key = fmtKey.format(d);
    if (key !== prevKey) {
      const day = el("div", "day");
      day.append(el("span", null, dayLabel(d, key)));
      frag.append(day);
      prevKey = key;
      prev = null;
    }
    const cont = !!prev && m.kind === "chat" && prev.kind === "chat" && prev.sender === m.sender
      && d - new Date(prev.ts) < GROUP_MS;
    frag.append(messageRow(m, d, cont));
    prev = m;
  }
  box.replaceChildren(frag);
  if (mode === "bottom" || (mode === "append" && atBottom)) box.scrollTop = box.scrollHeight;
  else if (mode === "prepend") box.scrollTop = box.scrollHeight - prevH + prevTop;
  else box.scrollTop = prevTop;
}

async function markRead() {
  const r = roomOf(state.current);
  if (!r || !state.msgs.length || document.hidden) return;
  const last = state.msgs[state.msgs.length - 1].id;
  if (last > r.last_read) {
    try {
      const d = await call("read", { room: r.room, message_id: last });
      r.last_read = d.last_read;
    } catch { return; }
  }
  if (r.unread) { r.unread = 0; renderSidebar(); }
}

function addMessage(m) {
  if (state.msgs.some((x) => x.id === m.id)) return false;
  state.msgs.push(m);
  return true;
}

function onMessage(m) {
  if (m.room === state.current) {
    if (!addMessage(m)) return;
    renderMessages("append");
    if (document.hidden) {
      const r = roomOf(m.room);
      if (r) { r.unread += 1; renderSidebar(); }
    } else {
      markRead();
    }
  } else {
    const r = roomOf(m.room);
    if (r) { r.unread += 1; renderSidebar(); } else loadRooms().catch(() => {});
  }
}

// ---------------------------------------------------------------- 창
let closeCurrent = null;

function openModal({ title, body, actions = [], wide = false }) {
  const root = $("#modal-root");
  $("#modal-title").textContent = title;
  $("#modal-body").replaceChildren(body);
  const act = $("#modal-actions");
  act.replaceChildren(...actions.map((a) => {
    const b = el("button", a.kind || "", a.label);
    b.type = "button";
    b.onclick = a.onClick;
    return b;
  }));
  act.hidden = actions.length === 0;
  root.querySelector(".modal").classList.toggle("wide", wide);
  const back = document.activeElement;
  root.hidden = false;
  closeCurrent = () => {
    root.hidden = true;
    $("#modal-body").replaceChildren();
    closeCurrent = null;
    if (back && back.focus) back.focus();
  };
  const first = root.querySelector("#modal-body input, #modal-body select, #modal-actions .primary, #modal-actions .danger");
  (first || $("#modal-x")).focus();
}

function closeModal() {
  if (closeCurrent) closeCurrent();
}

function formField(label, control, help) {
  const l = el("label", null, label);
  l.append(control);
  if (help) l.append(el("small", null, help));
  return l;
}

function newRoomDialog() {
  const f = el("form", "form");
  const input = el("input");
  input.id = "new-room-name";
  input.maxLength = 64;
  input.required = true;
  input.placeholder = "예: 프로젝트 회의";
  f.append(formField("채팅방 이름", input, "비공개 채팅방으로 만들어집니다. 만든 뒤에 팀원을 초대할 수 있습니다."));
  const submit = async () => {
    const name = input.value.trim();
    if (!name) { input.focus(); return; }
    try {
      const d = await call("room_create", { name });
      closeModal();
      await loadRooms();
      await openRoom(d.room);
      toast("채팅방을 만들었습니다.");
    } catch (e) { toast(e.message, "error"); }
  };
  f.onsubmit = (ev) => { ev.preventDefault(); submit(); };
  openModal({ title: "채팅방 만들기", body: f, actions: [
    { label: "취소", onClick: closeModal }, { label: "만들기", kind: "primary", onClick: submit }] });
}

function inviteDialog() {
  const r = roomOf(state.current);
  if (!r) return;
  const inRoom = new Set(r.members.map((m) => m.username));
  const people = state.users.filter((u) => !inRoom.has(u.username) && (!u.status || u.status === "active"));
  if (!people.length) {
    openModal({ title: "팀원 초대", body: el("p", "muted", "초대할 수 있는 팀원이 없습니다. 승인된 팀원이 모두 이미 참여하고 있습니다."),
      actions: [{ label: "닫기", onClick: closeModal }] });
    return;
  }
  const sel = el("select");
  sel.id = "invite-select";
  for (const u of people) {
    const o = el("option", null, `${u.display_name} (@${u.username})`);
    o.value = u.username;
    sel.append(o);
  }
  const f = el("form", "form");
  f.append(formField("초대할 팀원", sel, "초대된 팀원은 이전 대화 내용도 볼 수 있습니다."));
  const submit = async () => {
    const who = people.find((u) => u.username === sel.value);
    try {
      await call("invite", { room: r.room, username: sel.value });
      closeModal();
      await loadRooms();
      toast(`${who ? who.display_name : sel.value} 님을 초대했습니다.`);
    } catch (e) { toast(e.message, "error"); }
  };
  f.onsubmit = (ev) => { ev.preventDefault(); submit(); };
  openModal({ title: "팀원 초대", body: f, actions: [
    { label: "취소", onClick: closeModal }, { label: "초대하기", kind: "primary", onClick: submit }] });
}

function leaveDialog() {
  const r = roomOf(state.current);
  if (!r) return;
  openModal({ title: "채팅방 나가기", body: el("p", null,
    `'${roomName(r)}' 채팅방에서 나가시겠습니까? 나간 뒤에는 다른 구성원이 다시 초대해야 들어올 수 있습니다.`),
    actions: [{ label: "취소", onClick: closeModal }, { label: "나가기", kind: "danger", onClick: async () => {
      try {
        await call("leave", { room: r.room });
        closeModal();
        clearRoom();
        await loadRooms();
        if (state.rooms.length) await openRoom(state.rooms[0].room);
      } catch (e) { toast(e.message, "error"); }
    } }] });
}

// ---------------------------------------------------------------- 계정 관리
async function openAdmin() {
  const wrap = el("div");
  wrap.id = "admin-wrap";
  wrap.append(el("p", "muted", "계정 목록을 불러오고 있습니다…"));
  openModal({ title: "계정 관리", body: wrap, wide: true });
  try { await loadAdmin(); } catch (e) { toast(e.message, "error"); }
}

async function loadAdmin() {
  const wrap = $("#admin-wrap");
  if (!wrap) return;
  const data = await call("users");
  const owner = state.me.role === "owner";
  const users = data.users.slice().sort((a, b) => (a.status === "pending" ? 0 : 1) - (b.status === "pending" ? 0 : 1));
  const head = el("tr");
  for (const h of ["이름", "권한", "상태", "관제방", "관리"]) head.append(el("th", null, h));
  const thead = el("thead");
  thead.append(head);
  const tbody = el("tbody");
  for (const u of users) {
    const tr = el("tr", u.status === "pending" ? "pending" : "");
    const who = el("td");
    const cell = el("div", "who-cell");
    const names = el("div");
    names.append(el("b", null, u.display_name), el("span", "muted small", "@" + u.username));
    cell.append(avatar(u.display_name, "sm"), names);
    who.append(cell);
    const role = el("td");
    role.append(el("span", "pill role-" + u.role, ROLE[u.role] || u.role));
    const st = el("td");
    st.append(el("span", "pill st-" + u.status, STATUS[u.status] || u.status));
    const soc = el("td");
    if (u.soc) soc.append(el("span", "pill soc", "참여 중"));
    const actTd = el("td");
    const acts = el("div", "acts");
    const btn = (label, type, payload, kind) => {
      const b = el("button", "sm " + (kind || ""), label);
      b.type = "button";
      b.onclick = async () => {
        b.disabled = true;
        try { await call(type, { username: u.username, ...payload }); await loadAdmin(); }
        catch (e) { toast(e.message, "error"); b.disabled = false; }
      };
      acts.append(b);
    };
    if (u.status === "pending") btn("승인", "approve", {}, "primary");
    if (u.role !== "owner" && u.status !== "pending" && (owner || u.role === "user")) {
      if (u.status === "active") btn("이용 정지", "set_status", { status: "disabled" }, "danger");
      else btn("정지 해제", "set_status", { status: "active" });
    }
    if (owner && u.role !== "owner" && u.status === "active") {
      if (u.role === "user") btn("관리자 지정", "set_role", { role: "admin" });
      else btn("관리자 해제", "set_role", { role: "user" });
    }
    if (u.status === "active") {
      if (u.soc) btn("관제방에서 제외", "soc_member", { action: "remove" });
      else btn("관제방에 추가", "soc_member", { action: "add" });
    }
    actTd.append(acts);
    tr.append(who, role, st, soc, actTd);
    tbody.append(tr);
  }
  const table = el("table", "admin-table");
  table.append(thead, tbody);
  const scroll = el("div", "table-scroll");
  scroll.append(table);
  wrap.replaceChildren(scroll, el("p", "muted small",
    "가입을 승인하면 일반 채팅방에 자동으로 참여됩니다. 관리자 지정과 해제는 소유자만 할 수 있습니다. 관제방은 여기에서 추가한 계정에만 보입니다."));
}

// ---------------------------------------------------------------- 좁은 화면과 입력 칸
function closeSide() {
  document.body.classList.remove("side-open");
  $("#scrim").hidden = true;
}

function autosize() {
  const ta = $("#composer-input");
  ta.style.height = "auto";
  ta.style.height = Math.min(ta.scrollHeight, 200) + "px";
  $("#send-btn").disabled = !ta.value.trim();
}

// ---------------------------------------------------------------- 이벤트
function bind() {
  document.querySelectorAll(".seg button").forEach((b) => { b.onclick = () => showTab(b.dataset.tab); });

  $("#login-form").onsubmit = async (ev) => {
    ev.preventDefault();
    const f = ev.target;
    try {
      await ensureSocket();
      const data = await call("login", { username: f.username.value.trim(), password: f.password.value });
      f.password.value = "";
      await enterMain(data);
    } catch (e) { setAuthMsg(e.message, false); }
  };

  $("#signup-form").onsubmit = async (ev) => {
    ev.preventDefault();
    const f = ev.target;
    const username = f.username.value.trim();
    const password = f.password.value;
    try {
      await ensureSocket();
      const d = await call("signup", { username, display_name: f.display_name.value.trim(), password });
      f.reset();
      if (d.status === "active") {
        // 첫 가입자(owner)는 바로 쓸 수 있으므로 같은 아이디로 이어서 로그인한다
        await enterMain(await call("login", { username, password }));
        toast("첫 번째 가입자여서 소유자로 등록되었습니다.");
      } else {
        showTab("login");
        $("#login-username").value = username;
        setAuthMsg("가입 신청이 완료되었습니다. 관리자가 승인하면 로그인할 수 있습니다.", true);
      }
    } catch (e) { setAuthMsg(e.message, false); }
  };

  $("#logout-btn").onclick = async () => {
    try { await call("logout"); } catch { /* 이미 끊김 */ }
    logoutLocal("");
  };

  const ta = $("#composer-input");
  ta.addEventListener("input", autosize);
  ta.addEventListener("keydown", (ev) => {
    if (ev.key === "Enter" && !ev.shiftKey && !ev.isComposing) {
      ev.preventDefault();
      $("#send-form").requestSubmit();
    }
  });
  $("#send-form").onsubmit = async (ev) => {
    ev.preventDefault();
    const body = ta.value;
    const code = state.current;
    if (!body.trim() || !code) return;
    ta.value = "";
    autosize();
    try {
      // 보낸 사람 이름을 매번 함께 보낸다(서버 프로토콜의 sender 칸)
      const d = await call("send", { room: code, body, sender: state.me.display_name });
      if (d.message && state.current === code && addMessage(d.message)) renderMessages("bottom");
    } catch (e) {
      ta.value = body;
      autosize();
      toast(e.message, "error");
    }
  };

  $("#new-room-btn").onclick = newRoomDialog;
  $("#invite-btn").onclick = inviteDialog;
  $("#leave-btn").onclick = leaveDialog;
  $("#admin-btn").onclick = openAdmin;
  $("#members-btn").onclick = () => {
    state.membersOpen = !state.membersOpen;
    const r = roomOf(state.current);
    if (r) renderMembers(r);
  };
  $("#members-close").onclick = () => {
    state.membersOpen = false;
    const r = roomOf(state.current);
    if (r) renderMembers(r);
  };
  $("#menu-btn").onclick = () => {
    document.body.classList.add("side-open");
    $("#scrim").hidden = false;
  };
  $("#scrim").onclick = closeSide;
  $("#modal-x").onclick = closeModal;
  $("#modal-root").addEventListener("mousedown", (ev) => { if (ev.target.id === "modal-root") closeModal(); });
  document.addEventListener("keydown", (ev) => {
    if (ev.key !== "Escape") return;
    if (closeCurrent) closeModal();
    else if (document.body.classList.contains("side-open")) closeSide();
    else if (state.membersOpen) $("#members-close").click();
  });
  document.addEventListener("visibilitychange", () => { if (!document.hidden) markRead(); });
}

async function boot() {
  bind();
  try {
    await connect();
    await resume();
  } catch {
    logoutLocal("");
  }
}

boot();
