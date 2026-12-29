const API_URL = new URL("../api/index.php", window.location.href).toString();
let userId = sessionStorage.getItem("subtext_legacy_id") || "";
let username = "";
let currentCourse = "";
let cabinetData = null;
let notificationsCache = [];
let notificationsLoadedOnce = false;
let notificationsTimer = null;
let soundUnlocked = false;
let lessonCalendar = null;
let slotsRequestId = 0;
let groupSlotsRequestId = 0;
const OTHER_MATERIALS_GROUP = "Другое";
const selectedMaterialsSort = {};

function setText(id, value) {
  const el = document.getElementById(id);
  if (el) el.textContent = value;
}

function getCurrentCourse() {
  return currentCourse || cabinetData?.user?.courses?.[0] || "english";
}

function buildUrl(params = {}) {
  const url = new URL(API_URL);
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== "") {
      url.searchParams.set(key, String(value));
    }
  });
  return url.toString();
}

function readCsrfCookie() {
  const item = document.cookie.split("; ").find(part => part.startsWith("subtext_student_csrf="));
  return item ? decodeURIComponent(item.slice("subtext_student_csrf=".length)) : "";
}

async function authorizedFetch(url, options = {}) {
  const headers = new Headers(options.headers || {});
  const method = String(options.method || "GET").toUpperCase();
  if (options.body && !headers.has("Content-Type")) headers.set("Content-Type", "application/json");
  if (!["GET", "HEAD", "OPTIONS"].includes(method)) {
    const csrf = readCsrfCookie();
    if (csrf) headers.set("X-CSRF-Token", csrf);
  }
  const response = await fetch(url, { ...options, headers, credentials: "same-origin" });
  if (response.status === 401) {
    sessionStorage.removeItem("subtext_legacy_id");
    sessionStorage.removeItem("subtext_student_id");
    window.location.replace("index.html");
  }
  return response;
}

function escapeHtml(value = "") {
  return String(value).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

function escapeAttr(value = "") {
  return escapeHtml(value).replace(/`/g, "&#96;");
}

function normalizeNotification(raw = {}, index = 0) {
  if (typeof raw === "string") {
    return {
      id: `text-${index}-${raw}`,
      title: "Уведомление",
      text: raw,
      date: "",
      read: false,
      sound: true,
    };
  }

  return {
    id: String(raw.id || raw.date || raw.title || raw.text || raw.message || index),
    title: raw.title || raw.Заголовок || "Уведомление",
    text: raw.text || raw.message || raw.Текст || raw.Сообщение || "",
    date: raw.date || raw.Дата || raw.createdAt || "",
    read: raw.read === true || raw.read === "TRUE" || raw.status === "read" || raw.Статус === "прочитано",
    sound: raw.sound !== false && raw.sound !== "FALSE" && raw.sound !== "нет",
  };
}
function normalizeCourseName(course = "") {
  return String(course || "").trim().toLowerCase();
}

function normalizeMaterialsSort(value = "") {
  return String(value || "").trim().toLowerCase();
}

function getCourseLabel(course = "") {
  const labels = {
    english: "Английский",
    english2: "Английский 2",
    physics: "Физика",
    math: "Математика",
    biology: "Биология",
    chemistry: "Химия",
    french: "Французский",
    french2: "Французский 2",
    spanish: "Испанский",
    español: "Испанский",
  };
  const normalized = normalizeCourseName(course);
  return labels[normalized] || String(course || "Предмет").trim();
}

function getCourseMappedValue(source, course, fallback = "") {
  if (source === undefined || source === null || source === "") return fallback;
  if (typeof source !== "object" || Array.isArray(source)) return source;

  const normalized = normalizeCourseName(course);
  const candidates = [
    course,
    normalized,
    `progress_${normalized}`,
    `level_${normalized}`,
    `${normalized}_progress`,
    `${normalized}_level`,
  ].filter(Boolean);

  for (const key of candidates) {
    if (Object.prototype.hasOwnProperty.call(source, key) && source[key] !== "") {
      return source[key];
    }
  }

  return fallback;
}

function getCourseProgress(course = getCurrentCourse()) {
  const user = cabinetData?.user || {};
  const progressSource = user.progressByCourse || user.progresses || user.courseProgress || user.progress;
  return Math.max(0, Math.min(Number(getCourseMappedValue(progressSource, course, 0)) || 0, 100));
}

function getLessonsRemainingText() {
  const user = cabinetData?.user || {};
  const value = user.lessonsRemaining
    ?? user.paidLessons
    ?? user.remainingLessons
    ?? user.lessons_left
    ?? user.lessonsLeft
    ?? user['осталось уроков']
    ?? user['оплаченные уроки'];
  return value === undefined || value === null || value === '' ? '—' : value;
}

function getCourseRank(course = getCurrentCourse()) {
  const user = cabinetData?.user || {};
  const normalized = normalizeCourseName(course);
  const sources = [user.ranks, user.rankings, user.schoolRanks, user.courseRanks, user.rank];

  for (const source of sources) {
    const value = getCourseMappedValue(source, course, "");
    if (value !== undefined && value !== null && value !== "") return value;
  }

  if (user[`rank_${normalized}`] !== undefined) return user[`rank_${normalized}`];
  if (user[`schoolRank_${normalized}`] !== undefined) return user[`schoolRank_${normalized}`];
  return "";
}

function getMappedLink(source, course) {
  if (!source) return "";

  const normalized = normalizeCourseName(course);
  const readLink = (value) => {
    if (!value) return "";
    if (typeof value === "string") return value.trim();
    if (typeof value !== "object" || Array.isArray(value)) return "";
    return String(value.link || value.url || value.form || value.formUrl || "").trim();
  };

  if (Array.isArray(source)) {
    const item = source.find(entry => normalizeCourseName(entry?.course || entry?.subject || entry?.name || entry?.title) === normalized);
    return readLink(item);
  }

  if (typeof source === "object") {
    const candidates = [course, normalized, `form_${normalized}`, `${normalized}_form`].filter(Boolean);
    for (const key of candidates) {
      if (Object.prototype.hasOwnProperty.call(source, key)) {
        const link = readLink(source[key]);
        if (link) return link;
      }
    }
  }

  return readLink(source);
}

function renderCourseProgressMeta(course = getCurrentCourse()) {
  const progressValue = getCourseProgress(course);
  const rankValue = getCourseRank(course);
  const courseLabel = getCourseLabel(course);

  setText("progress", progressValue);
  renderProgress(progressValue);

  const rankEl = document.getElementById("course-rank");
  if (!rankEl) return;

  if (!rankValue) {
    rankEl.textContent = `Рейтинг по предмету «${courseLabel}» пока не указан`;
    return;
  }

  const rankText = String(rankValue).trim();
  const looksLikeNumber = /^\d+$/.test(rankText);
  rankEl.innerHTML = looksLikeNumber
    ? `<strong>${escapeHtml(rankText)} место</strong> по школе — ${escapeHtml(courseLabel)}`
    : `${escapeHtml(rankText)} — ${escapeHtml(courseLabel)}`;
}

function unlockNotificationSound() {
  soundUnlocked = true;
}

function playNotificationSound() {
  if (!soundUnlocked) return;

  try {
    const AudioContext = window.AudioContext || window.webkitAudioContext;
    if (!AudioContext) return;

    const ctx = new AudioContext();
    const gain = ctx.createGain();
    gain.gain.setValueAtTime(0.0001, ctx.currentTime);
    gain.gain.exponentialRampToValueAtTime(0.08, ctx.currentTime + 0.03);
    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.7);
    gain.connect(ctx.destination);

    [660, 880].forEach((freq, index) => {
      const osc = ctx.createOscillator();
      osc.type = "sine";
      osc.frequency.setValueAtTime(freq, ctx.currentTime + index * 0.14);
      osc.connect(gain);
      osc.start(ctx.currentTime + index * 0.14);
      osc.stop(ctx.currentTime + 0.45 + index * 0.14);
    });

    setTimeout(() => ctx.close(), 900);
  } catch (e) {
    console.warn("Notification sound is unavailable", e);
  }
}

function parseNotificationsValue(value) {
  if (!value) return [];
  if (Array.isArray(value)) return value;

  return String(value)
    .split(/\n|\|/)
    .map(item => item.trim())
    .filter(Boolean);
}

function collectNotificationsFromData(data = {}) {
  const u = data.user || {};
  const candidates = [
    data.notifications,
    data.messages,
    data.items,
    data.notification,
    data.уведомления,
    data.Уведомления,
    u.notifications,
    u.notification,
    u.уведомления,
    u.Уведомления,
    u.notice,
    u.notices,
  ];

  let results = [];

  for (const candidate of candidates) {
    if (!candidate) continue;

    // если массив объектов, фильтруем по userId
    if (Array.isArray(candidate)) {
      const filtered = candidate.filter(item => {
        const idsRaw = String(item.userId || item.userids || item.Получатели || "").trim();
        if (!idsRaw) return false;
        const ids = idsRaw.split(",").map(id => id.trim());
        return ids.includes(String(userId));
      });
      if (filtered.length) {
        results = filtered;
        break;
      }
    } else if (typeof candidate === "string") {
      const parsed = parseNotificationsValue(candidate);
      if (parsed.length) {
        results = parsed.map(text => ({ title: "Уведомление", text, read: false, sound: true }));
        break;
      }
    }
  }

  return results;
}


function renderNotifications(items = []) {
  const listEl = document.getElementById("notify-list");
  const countEl = document.getElementById("notify-count");
  if (!listEl || !countEl) return;

  notificationsCache = items.map(normalizeNotification);
  const unreadCount = notificationsCache.filter(item => !item.read).length;

  countEl.textContent = unreadCount > 99 ? "99+" : String(unreadCount);
  countEl.style.display = unreadCount ? "flex" : "none";

  listEl.innerHTML = notificationsCache.length
    ? notificationsCache.map(item => `
      <div class="notify-item ${item.read ? "" : "unread"}">
        <div class="notify-title">${escapeHtml(item.title)}</div>
        <div class="notify-text">${escapeHtml(item.text)}</div>
        ${item.date ? `<div class="notify-date">${escapeHtml(item.date)}</div>` : ""}
      </div>
    `).join("")
    : '<div class="notify-empty">Пока нет уведомлений</div>';
}

async function loadNotifications({ silent = false } = {}) {
  if (!userId) return;

  try {
    const res = await authorizedFetch(buildUrl({ action: "get_notifications", userId }));
    const data = await res.json();

    // ==== ИСПРАВЛЕНИЕ: получаем массив уведомлений прямо из API ====
    const rawNotifications = Array.isArray(data.notifications) ? data.notifications : [];

    if (!rawNotifications.length && data.success === false) {
      throw new Error(data.error || "Notifications action is unavailable");
    }

    if (!rawNotifications.length && notificationsCache.length) {
      notificationsLoadedOnce = true;
      return;
    }

    const nextNotifications = rawNotifications.map(normalizeNotification);
    const previousIds = new Set(notificationsCache.map(item => item.id));
    const hasNewSoundNotification = notificationsLoadedOnce
      && nextNotifications.some(item => !item.read && item.sound && !previousIds.has(item.id));

    renderNotifications(nextNotifications);

    if (!silent && hasNewSoundNotification) {
      playNotificationSound();
    }

    notificationsLoadedOnce = true;
  } catch (e) {
    const fallbackList = collectNotificationsFromData(cabinetData || {});

    if (fallbackList.length) {
      renderNotifications(fallbackList);
    }

    console.warn("Notifications API is unavailable", e);
  }
}
function startNotificationsPolling() {
  if (notificationsTimer) clearInterval(notificationsTimer);
  loadNotifications({ silent: true });
  notificationsTimer = setInterval(() => loadNotifications(), 60000);
}

function toggleNotifications() {
  unlockNotificationSound();
  const panel = document.getElementById("notify-panel");
  if (!panel) return;

  const isOpening = panel.classList.contains("hidden");
  panel.classList.toggle("hidden");

  // Открытие панели заменяет отдельную кнопку «Прочитано».
  if (isOpening) markNotificationsRead();
}

function markNotificationsRead() {
  const hasUnreadNotifications = notificationsCache.some(item => !item.read);
  renderNotifications(notificationsCache.map(item => ({ ...item, read: true })));

  if (!userId || !hasUnreadNotifications) return;

  // Запрос намеренно не ожидается: отметка в readBy сохраняется в таблицу,
  // но недоступность необязательного action не может задержать кабинет или
  // помешать ученику открыть уведомления.
  authorizedFetch(buildUrl({ action: "mark_notifications_read" }), { method: "POST", body: JSON.stringify({ action: "mark_notifications_read" }), keepalive: true })
    .then(res => {
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
    })
    .catch(error => console.warn("Cannot mark notifications as read", error));
}






const WEEKDAY_ALIASES = {
  0: ["воскресенье", "воскресеньям", "вс", "воск"],
  1: ["понедельник", "понедельникам", "пн"],
  2: ["вторник", "вторникам", "вт"],
  3: ["среда", "среду", "средам", "ср"],
  4: ["четверг", "четвергам", "чт"],
  5: ["пятница", "пятницу", "пятницам", "пт"],
  6: ["суббота", "субботу", "субботам", "сб"],
};

function parseWeekday(text = "") {
  const normalized = String(text).toLowerCase();
  for (const [day, aliases] of Object.entries(WEEKDAY_ALIASES)) {
    if (aliases.some(alias => new RegExp(`(^|[^а-яё])${alias}([^а-яё]|$)`, "i").test(normalized))) {
      return Number(day);
    }
  }
  return null;
}

function nextDateForWeekday(dayOfWeek) {
  const now = new Date();
  const result = new Date(now);
  result.setHours(0, 0, 0, 0);
  const daysAhead = (dayOfWeek - result.getDay() + 7) % 7;
  result.setDate(result.getDate() + daysAhead);
  return result;
}

function parseDateParts(dateText = "") {
  const value = String(dateText).trim();
  const isoMatch = value.match(/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/);
  if (isoMatch) {
    const year = Number(isoMatch[1]);
    const month = Number(isoMatch[2]) - 1;
    const day = Number(isoMatch[3]);
    const isoDate = new Date(year, month, day);
    return isoDate.getFullYear() === year && isoDate.getMonth() === month && isoDate.getDate() === day ? isoDate : null;
  }
  const match = value.match(/(\d{1,2})[.\/-](\d{1,2})(?:[.\/-](\d{2,4}))?/);
  if (!match) return null;
  const day = Number(match[1]);
  const month = Number(match[2]) - 1;
  const currentYear = new Date().getFullYear();
  const year = match[3] ? Number(match[3].length === 2 ? `20${match[3]}` : match[3]) : currentYear;
  const date = new Date(year, month, day);
  return date.getFullYear() === year && date.getMonth() === month && date.getDate() === day ? date : null;
}

function parseTimeParts(timeText = "") {
  const match = String(timeText).match(/(?:^|[^\d.\/-])(\d{1,2})[:.](\d{2})(?![.\/-]\d)/);
  if (!match) return null;

  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  if (hours > 23 || minutes > 59) return null;
  return { hours, minutes };
}

function combineDateAndTime(date, timeParts) {
  if (!date || !timeParts) return null;
  const result = new Date(date);
  result.setHours(timeParts.hours, timeParts.minutes, 0, 0);
  return result;
}

function parseLessonDateTime(item = {}) {
  if (item.startDate instanceof Date && !isNaN(item.startDate.getTime())) return item.startDate;

  const rawStart = item.start || item.datetime || item.dateTime || item.date_time || item.begin || item["Дата и время"] || "";
  if (rawStart) {
    const exactDate = parseDateParts(rawStart);
    const exactTime = parseTimeParts(String(rawStart).replace(/\d{1,2}[.\/-]\d{1,2}(?:[.\/-]\d{2,4})?/, ""));
    const combined = combineDateAndTime(exactDate, exactTime);
    if (combined) return combined;

    const d = new Date(rawStart);
    if (!isNaN(d.getTime()) && !/^\d{1,2}[:.]\d{2}$/.test(String(rawStart).trim())) return d;
  }

  const rawDate = item.date || item.lessonDate || item["Дата"] || "";
  const rawTime = item.time || item.lessonTime || item["Время"] || "";
  const date = parseDateParts(rawDate);
  const time = parseTimeParts(rawTime);
  const combined = combineDateAndTime(date, time);
  if (combined) return combined;

  if (rawDate && rawTime) {
    const d = new Date(`${rawDate} ${rawTime}`.trim());
    if (!isNaN(d.getTime())) return d;
  }
  return null;
}


function inferScheduleCourse(line = "", fallback = "") {
  const subjects = [
    ["english2", ["английский 2", "english 2", "english2", "english_2", "english-2"]],
    ["english", ["английский", "англ", "english"]],
    ["physics", ["физика", "физику", "physics"]],
    ["math", ["математика", "математику", "math"]],
    ["biology", ["биология", "биологию", "biology"]],
    ["chemistry", ["химия", "химию", "chemistry"]],
    ["french2", ["французский 2", "french 2", "french2", "french_2", "french-2"]],
    ["french", ["французский", "французскому", "french"]],
    ["spanish", ["испанский", "испанскому", "spanish"]],
  ];

  // Для 2+ предметов предмет обязан стоять перед двоеточием.
  const prefix = String(line).split(":")[0].trim().toLowerCase();
  const explicit = subjects.find(([, aliases]) =>
    aliases.some(alias => prefix === alias)
  );
  if (explicit) return explicit[0];

  // Старый формат одного предмета: название предмета отсутствует,
  // поэтому используем fallback только если он явно передан.
  return normalizeCourseName(fallback);
}

function inferScheduleSubject(line = "", fallback = getCourseLabel(getCurrentCourse())) {
  return getCourseLabel(inferScheduleCourse(line, fallback));
}

function parseScheduleText(scheduleText = "", fallbackCourse = "") {
  const courseLabel = fallbackCourse ? getCourseLabel(fallbackCourse) : "";

  // В много-предметном расписании записи могут храниться одной строкой:
  // "English: 07.10.2026 в 16:30, French: 06.10.2026 в 15:20".
  // Поэтому разделяем не только перед датой, но и перед названием предмета.
  return String(scheduleText)
    // Основной формат 2+ предметов:
    // "English: 07.10.2026 в 16:30, French: 08.10.2026 в 15:20"
    // Каждая запись отделяется по запятой именно перед следующим
    // "Предмет:".
    .split(/\n|;|,(?=\s*(?:(?:[^,;\n:]+)\s*:\s*)?\d{1,2}[.\/-]\d{1,2}(?:[.\/-]\d{2,4})?)/)
    .map(line => line.trim())
    .filter(Boolean)
    .map((line, index) => {
      const explicitDate = parseDateParts(line);
      const time = parseTimeParts(line.replace(/\d{1,2}[.\/-]\d{1,2}(?:[.\/-]\d{2,4})?/, ""));
      const weekday = parseWeekday(line);
      const date = explicitDate || (weekday === null ? null : nextDateForWeekday(weekday));
      const startDate = combineDateAndTime(date, time);
      if (!startDate) return null;

      // Явная календарная дата всегда является фактической датой урока.
      // Исторические занятия нельзя переносить в будущее: они нужны для истории.
      // Только записи без даты (по дню недели) рассчитываются относительно текущей недели.
      if (startDate < new Date() && weekday !== null && !explicitDate) {
        startDate.setDate(startDate.getDate() + 7);
      }

      const title = line
        .replace(/\d{1,2}[.\/-]\d{1,2}(?:[.\/-]\d{2,4})?/, "")
        .replace(/\d{1,2}[:.]\d{2}/, "")
        .replace(/понедельник(?:ам)?|вторник(?:ам)?|сред[ауам]*|четверг(?:ам)?|пятниц[ауам]*|суббот[ауам]*|воскресенье|воскресеньям|пн|вт|ср|чт|пт|сб|вс/gi, "")
        .replace(/^[^:]+:\s*/, "")
        .replace(/^в\s+/i, "")
        .replace(/[—–-]+/g, " ")
        .replace(/\s+/g, " ")
        .trim();

      const explicitCourse = inferScheduleCourse(line, "");
      const scheduleCourse = explicitCourse || normalizeCourseName(fallbackCourse);
      const subject = explicitCourse
        ? getCourseLabel(explicitCourse)
        : (fallbackCourse ? getCourseLabel(fallbackCourse) : "Предмет");

      return {
        id: `schedule-${index}-${startDate.getTime()}`,
        title: title || subject,
        subject,
        course: scheduleCourse,
        fromScheduleText: true,
        topic: title,
        startDate,
        date: line,
        time: line,
        duration: "",
        link: String(cabinetData?.user?.link || "").trim(),
      };
    })
    .filter(Boolean);
}

function parseScheduleWallTime(dateValue, timeValue, fallbackValue) {
  const dateText = String(dateValue || "").trim();
  const timeText = String(timeValue || "").trim();
  let year, month, day, hour = 0, minute = 0;
  let match = dateText.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (match) {
    [, year, month, day] = match;
  } else {
    match = dateText.match(/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/);
    if (match) { day = match[1]; month = match[2]; year = match[3]; }
  }
  const timeMatch = timeText.match(/^(\d{1,2})[:.](\d{2})(?::\d{2})?$/);
  if (timeMatch) { hour = Number(timeMatch[1]); minute = Number(timeMatch[2]); }
  if (year && month && day) {
    const result = new Date(Number(year), Number(month) - 1, Number(day), hour, minute, 0, 0);
    if (result.getFullYear() === Number(year) && result.getMonth() === Number(month) - 1 && result.getDate() === Number(day)) return result;
  }
  // Compatibility fallback for records without display fields: interpret the SQL datetime
  // components literally instead of letting the browser apply its own timezone.
  const raw = String(fallbackValue || dateText || "").trim();
  const sqlMatch = raw.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
  if (sqlMatch) return new Date(Number(sqlMatch[1]), Number(sqlMatch[2]) - 1, Number(sqlMatch[3]), Number(sqlMatch[4]), Number(sqlMatch[5]));
  const parsed = new Date(raw);
  return isNaN(parsed.getTime()) ? null : parsed;
}

function collectScheduleItems({ courseFilter = false } = {}) {
  const user = cabinetData?.user || {};
  const courses = Array.isArray(user.courses) ? user.courses : [];

  // API display date/time are wall-clock values in the school's timezone.
  // Build a local Date from those exact values; do not parse UTC starts_at first.
  const structuredSchedule = Array.isArray(cabinetData?.schedule)
    ? cabinetData.schedule.map((entry, index) => {
        const startDate = parseScheduleWallTime(entry.date, entry.time, entry.starts_at);
        if (!startDate) return null;
        const course = normalizeCourseName(entry.course || "");
        const subject = course ? getCourseLabel(course) : String(entry.title || "Урок");
        return {
          id: String(entry.id || `schedule-${index}-${startDate.getTime()}`),
          title: String(entry.title || subject),
          subject,
          course,
          startDate,
          date: entry.date || entry.starts_at || "",
          time: entry.time || "",
          duration: "",
          link: String(entry.link || entry.description || "").trim(),
          status: String(entry.status || "booked")
        };
      }).filter(Boolean)
    : [];

  if (structuredSchedule.length) {
    return courseFilter
      ? structuredSchedule.filter(item => normalizeCourseName(item.course) === normalizeCourseName(getCurrentCourse()))
      : structuredSchedule;
  }

  // ВАЖНО: расписание всегда разбирается независимо от currentCourse.
  // При 2+ предметах нельзя передавать выбранную вкладку как fallback,
  // иначе один и тот же урок превращается то в English, то в French.
  const fallbackCourse = courses.length === 1 ? courses[0] : "";
  const parsedSchedule = user.schedule
    ? parseScheduleText(user.schedule, fallbackCourse)
    : [];

  if (!courseFilter) return parsedSchedule;

  return parsedSchedule.filter(item =>
    normalizeCourseName(item.course) === normalizeCourseName(getCurrentCourse())
  );
}

function getNextLesson() {
  const now = new Date();

  // Один и тот же глобальный массив расписания используется независимо
  // от выбранной вкладки предмета.
  return collectScheduleItems({ courseFilter: false })
    .filter(item => item.startDate instanceof Date && item.startDate.getTime() >= now.getTime() && item.status !== "cancelled" && item.status !== "missed")
    .sort((a, b) => a.startDate.getTime() - b.startDate.getTime())[0] || null;
}

function renderNextLesson() {
  const container = document.getElementById("next-lesson-card");
  if (!container) return;

  const lesson = getNextLesson();
  if (!lesson) {
    container.innerHTML = '<p style="color:var(--muted);line-height:1.7">Ближайший урок пока не назначен.</p>';
    return;
  }

  const rows = [
    `<div class="next-lesson-row"><small>Дата</small>${formatDate(lesson.startDate)}</div>`,
    `<div class="next-lesson-row"><small>Время</small>${formatTime(lesson.startDate)}</div>`
  ];

  // Предмет показываем только когда у ученика несколько предметов.
  if (shouldShowScheduleSubject()) {
    rows.push(`<div class="next-lesson-row"><small>Предмет</small>${escapeHtml(lesson.subject)}</div>`);
  }

  // Ссылка та же, что выводится в разделе «Расписание».
  // Кнопку показываем только если ссылка действительно заполнена.
  const lessonLink = String(lesson.link || "").trim();
  if (lessonLink) {
    rows.push(`<a href="${escapeAttr(lessonLink)}" target="_blank" rel="noopener" class="lesson-btn next-lesson-join-btn">Подключиться к занятию</a>`);
  }

  container.innerHTML = rows.join("");
}

function shouldShowScheduleSubject() {
  return (cabinetData?.user?.courses || []).length > 1;
}

function getScheduleDisplayTitle(item) {
  return shouldShowScheduleSubject()
    ? String(item.subject || item.title || "Урок").trim()
    : "Урок";
}

function openLessonCard(eventId) {
  const lesson = collectScheduleItems({ courseFilter: false })
    .find(item => item.id === String(eventId));
  if (!lesson) return;

  const dateTime = `${formatDate(lesson.startDate)} в ${formatTime(lesson.startDate)}`;
  alert(shouldShowScheduleSubject()
    ? `${lesson.subject}: ${dateTime}`
    : dateTime);
}

function renderCalendar() {
  const calendarEl = document.getElementById("lesson-calendar");
  const upcomingEl = document.getElementById("upcoming-lessons");
  if (!calendarEl || !upcomingEl) return;

  const rawItems = collectScheduleItems({ courseFilter: false })
    .filter(item => item.startDate instanceof Date && !isNaN(item.startDate.getTime()))
    .sort((a, b) => a.startDate.getTime() - b.startDate.getTime());

  // Убираем повторные записи одного предмета на одну дату и время.
  const seen = new Set();
  const items = rawItems.filter(item => {
    const key = [
      normalizeCourseName(item.course || item.subject || ""),
      item.startDate.getFullYear(), item.startDate.getMonth(), item.startDate.getDate(),
      item.startDate.getHours(), item.startDate.getMinutes()
    ].join("|");
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });

  const events = items.map((item, index) => ({
    id: String(item.id || `lesson-${index}-${item.startDate.getTime()}`),
    title: getScheduleDisplayTitle(item),
    // Локальный Date без toISOString(): не сдвигаем урок через UTC.
    start: item.startDate,
    ...(item.status === "cancelled" ? { backgroundColor: "#d92d20", borderColor: "#b42318" } : {}),
    ...(item.status === "missed" ? { backgroundColor: "#b54708", borderColor: "#93370d" } : {})
  }));

  if (window.FullCalendar) {
    if (!lessonCalendar) {
      lessonCalendar = new FullCalendar.Calendar(calendarEl, {
        initialView: "dayGridMonth", height: 330, contentHeight: 280,
        locale: "ru", firstDay: 1, dayMaxEvents: 2,
        headerToolbar: { left: "prev,next", center: "title", right: "today" },
        events: [],
        eventClick(info) { openLessonCard(info.event.id); }
      });
      lessonCalendar.render();
    }
    // Не пересоздаём календарь на каждом рендере — обновляем только события.
    lessonCalendar.removeAllEvents();
    events.forEach(event => lessonCalendar.addEvent(event));
    lessonCalendar.updateSize();
  } else {
    calendarEl.innerHTML = '<p style="padding:1rem;color:var(--muted)">Календарь временно недоступен</p>';
  }

  const now = new Date();
  const scheduleList = items.filter(item => item.startDate.getTime() >= now.getTime());
  upcomingEl.innerHTML = scheduleList.length
    ? scheduleList.map(item => `
      <button type="button" class="upcoming-item" onclick="openLessonCard('${escapeAttr(item.id)}')">
        <span class="upcoming-mark" style="${item.status === "cancelled" ? "background:#d92d20" : ""}"></span>
        <span><span class="upcoming-date">${formatDate(item.startDate)}</span><br>
        <span class="upcoming-time">${formatTime(item.startDate)}</span></span>
        ${shouldShowScheduleSubject() ? `<span class="upcoming-title">${escapeHtml(item.subject)}</span>` : ""}
        ${item.status === "cancelled" ? '<span style="color:#b42318;font-weight:700">Отменено</span>' : ""}
      </button>`
    ).join("")
    : '<p style="color:var(--muted);line-height:1.7">Ближайших занятий пока нет.</p>';
}

// ================= UI =================
function logoutCabinet() {
  window.location.href = "index.html";
}

function renderScheduleSummary() {
  const scheduleEl = document.getElementById("lesson-schedule");
  if (!scheduleEl) return;

  const items = collectScheduleItems({ courseFilter: false })
    .sort((a, b) => a.startDate - b.startDate);

  if (!items.length) {
    scheduleEl.textContent = "Не указано";
    return;
  }

  scheduleEl.innerHTML = items.map(item => {
    const dateTime = `${formatDate(item.startDate)} в ${formatTime(item.startDate)}`;
    return shouldShowScheduleSubject()
      ? `${escapeHtml(item.subject)}: ${dateTime}`
      : dateTime;
  }).join("<br>");
}

function showSection(sectionId) {
  document.querySelectorAll(".section").forEach(el => el.classList.add("hidden"));
  const el = document.getElementById(sectionId);
  if (el) el.classList.remove("hidden");
  if (sectionId === "schedule") loadSlots();
}

function confirmBuy(itemId, name, price) {
  if (confirm(`Хотите купить?\n\n${name}\nЦена: ${price} монет`)) buyItem(itemId);
}

function renderHomeworkCourseOptions() {
  const select = document.getElementById("homework-course");
  if (!select) return;
  const courses = Array.isArray(cabinetData?.user?.courses) ? cabinetData.user.courses : [];
  const availableCourses = courses.length ? courses : [getCurrentCourse()];
  const selected = availableCourses.some(course => normalizeCourseName(course) === normalizeCourseName(select.value))
    ? select.value
    : getCurrentCourse();
  select.innerHTML = availableCourses.map(course =>
    `<option value="${escapeAttr(course)}">${escapeHtml(getCourseLabel(course))}</option>`
  ).join("");
  select.value = availableCourses.find(course => normalizeCourseName(course) === normalizeCourseName(selected)) || availableCourses[0] || "";
}

function setCourse(course) {
  currentCourse = course;
  window.currentCourse = course;
  const levels = cabinetData?.user?.levels || {};
   setText("level", getCourseMappedValue(levels, course, "—") || "—");
  renderCourseProgressMeta(course);
  renderCourseTabs();
  renderCourseData();
  renderHomeworkCourseOptions();
  renderNextLesson();
  renderCalendar();
  renderScheduleSummary();
}

function renderCourseTabs() {
  const courses = cabinetData?.user?.courses || [];
  const profile = document.getElementById("profile");
  if (!profile) return;

  const profileTabs = document.getElementById("course-tabs-profile");
  let tabs = profileTabs || document.getElementById("course-tabs");

  if (!tabs) {
    tabs = document.createElement("div");
    tabs.id = "course-tabs";
    tabs.style.cssText = "display:flex; gap:8px; margin:10px 0; flex-wrap:wrap; justify-content:center;";
    profile.prepend(tabs);
  }

  if (courses.length <= 1) {
    tabs.innerHTML = "";
    tabs.classList?.add("hidden");
    return;
  }

  tabs.classList?.remove("hidden");
  tabs.innerHTML = courses.map(c =>
    `<button class="buy-btn" style="opacity:${normalizeCourseName(c) === normalizeCourseName(getCurrentCourse()) ? '1' : '0.5'}" onclick="setCourse('${escapeAttr(c)}')">
      ${escapeHtml(getCourseLabel(c))}
    </button>`
  ).join("");
}

// ================= LOAD DATA =================
async function loadData() {
  userId = sessionStorage.getItem("subtext_legacy_id") || "";
  if (!userId) {
    window.location.replace("index.html");
    return;
  }
  const loadingEl = document.getElementById("loading");
  if (loadingEl) { loadingEl.classList.remove("hidden"); loadingEl.style.display = "block"; loadingEl.textContent = "Загружаем…"; }
  await loadCabinet();
}

async function loadCabinet() {
  try {
    const res = await authorizedFetch(buildUrl({ userId }));
    let data;
    try { data = await res.json(); }
    catch (_) { throw new Error("Сервер вернул некорректный ответ (HTTP " + res.status + ")."); }
    if (!res.ok) throw new Error(data.error || ("Ошибка сервера HTTP " + res.status));
    if (!data.success) throw new Error(data.error || "Ошибка загрузки кабинета");

    cabinetData = data;
    const u = data.user || {};
    username = u.username || "";
    currentCourse = u.courses?.[0] || "english";
    window.currentCourse = currentCourse;
    renderHomeworkCourseOptions();

    setText("username", u.username || "—");
    setText("level", getCourseMappedValue(u.levels, currentCourse, "—") || "—");
    setText("coins", u.coins ?? 0);
    setText("shop-coins", u.coins ?? 0);
    setText("lessons-remaining", getLessonsRemainingText());
    renderCourseProgressMeta(currentCourse);
    const lessonLinkEl = document.getElementById("lesson-link");

if (lessonLinkEl) {
  if (u.link) {
    lessonLinkEl.innerHTML = `
      <a href="${u.link}"
         target="_blank"
         rel="noopener"
         class="lesson-btn">
         🎥 Подключиться к занятию
      </a>
    `;
  } else {
    lessonLinkEl.textContent = "Ссылка пока не назначена";
  }
}
    renderScheduleSummary();

    const avatarImg = document.getElementById("avatar-img");
    if (avatarImg) avatarImg.src = u.avatarUrl || "default-avatar.svg";

    renderCourseTabs();
    renderCourseData();
    renderNotifications(collectNotificationsFromData(data));
 
    document.getElementById("loading")?.classList.add("hidden");
    document.getElementById("main")?.classList.remove("hidden");
    renderNextLesson();
    renderCalendar();
    startNotificationsPolling();
  } catch (e) {
    console.error("Subtext cabinet load failed:", e);
    const loading = document.getElementById("loading");
    if (loading) {
      loading.classList.remove("hidden");
      loading.style.display = "block";
      loading.innerHTML = "";
      const message = document.createElement("p");
      message.textContent = "Не удалось загрузить данные кабинета. " + (e?.message || "Проверьте соединение и попробуйте ещё раз.");
      const retry = document.createElement("button");
      retry.type = "button";
      retry.textContent = "Повторить загрузку";
      retry.style.cssText = "margin:12px auto;padding:10px 18px;border:0;border-radius:10px;background:#315d7a;color:white;font:inherit;cursor:pointer";
      retry.addEventListener("click", () => { loading.textContent = "Загружаем…"; loadCabinet(); });
      loading.append(message, retry);
    }
    document.getElementById("main")?.classList.add("hidden");
  }
 }


async function toggleBookingHistory() {
  const panel = document.getElementById("booking-history");
  if (!panel) return;
  const opening = panel.classList.contains("hidden");
  panel.classList.toggle("hidden");
  if (opening) await loadBookingHistory();
}

async function loadBookingHistory() {
  const panel = document.getElementById("booking-history");
  if (!panel) return;
  panel.innerHTML = '<p style="color:var(--muted);padding:12px">Загружаем историю записей…</p>';
  try {
    const response = await authorizedFetch(buildUrl({ action: "get_booking_history", userId }));
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || "Не удалось загрузить историю.");
    const rows = data.bookings || [];
    if (!rows.length) {
      panel.innerHTML = '<p style="color:var(--muted);padding:12px">Записей пока нет.</p>';
      return;
    }
    const now = Date.now();
    panel.innerHTML = rows.map(item => {
      const status = item.status === "cancelled" ? "Отменено"
        : item.status === "missed" ? "Пропущено"
        : new Date(item.starts_at).getTime() < now ? "Состоялось" : "Предстоит";
      const cancelled = item.status === "cancelled";
      const missed = item.status === "missed";
      const course = getCourseLabel(item.course || item.course_name || "");
      return '<article style="padding:12px 14px;margin:8px 0;border:1px solid ' + (cancelled ? '#f2b8b5' : missed ? '#f2d0a5' : '#dceafa') + ';border-radius:14px;background:' + (cancelled ? '#fff3f2' : missed ? '#fff8ed' : '#fff') + '">' +
        '<div style="font-weight:700">' + escapeHtml(item.display_date_text || formatDate(item.starts_at)) + ' · ' + escapeHtml(item.display_time_text || formatTime(item.starts_at)) + '</div>' +
        '<div style="margin-top:4px;color:var(--muted)">' + escapeHtml(course) + (item.title && item.title !== "Индивидуальное занятие" ? ' · ' + escapeHtml(item.title) : '') + '</div>' +
        '<div style="margin-top:7px;font-weight:700;color:' + (cancelled ? '#b42318' : missed ? '#9a6700' : '#24547d') + '">' + status + '</div></article>';
    }).join("");
  } catch (error) {
    panel.innerHTML = '<p style="color:#b42318;padding:12px">' + escapeHtml(error.message || "Ошибка загрузки истории.") + '</p>';
  }
}

async function changeOwnStudentPassword() {
  const password = prompt("Введите новый пароль (не менее 10 символов):");
  if (password === null) return;
  if (password.length < 10 || password.length > 128) {
    alert("Пароль должен содержать от 10 до 128 символов.");
    return;
  }
  try {
    const response = await authorizedFetch(API_URL, {
      method: "POST",
      body: JSON.stringify({ action: "change_password", password })
    });
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || "Не удалось изменить пароль.");
    alert("Пароль успешно изменён.");
  } catch (error) {
    alert(error.message || "Ошибка при смене пароля.");
  }
}

async function changeStudentAvatar(input) {
  const file = input?.files?.[0];
  const status = document.getElementById("avatar-edit-status");
  if (!file) return;
  if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
    if (status) status.textContent = "Выберите изображение JPG, PNG или WEBP.";
    input.value = "";
    return;
  }
  if (file.size > 1.5 * 1024 * 1024) {
    if (status) status.textContent = "Размер изображения должен быть не больше 1,5 МБ.";
    input.value = "";
    return;
  }
  if (status) status.textContent = "Сохраняем аватар…";
  try {
    const dataUrl = await new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result || ""));
      reader.onerror = () => reject(new Error("Не удалось прочитать изображение."));
      reader.readAsDataURL(file);
    });
    const response = await authorizedFetch(API_URL, {
      method: "POST",
      body: JSON.stringify({ action: "update_avatar", image: dataUrl })
    });
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || "Не удалось сохранить аватар.");
    const avatarImg = document.getElementById("avatar-img");
    if (avatarImg) avatarImg.src = data.avatarUrl + (data.avatarUrl.includes("?") ? "&" : "?") + "v=" + Date.now();
    if (cabinetData?.user) cabinetData.user.avatarUrl = data.avatarUrl;
    if (status) status.textContent = "Аватар успешно обновлён.";
  } catch (error) {
    if (status) status.textContent = error.message || "Ошибка при сохранении аватара.";
  } finally {
    input.value = "";
  }
}

function renderProgress(progress) {
  const progressValue = Math.min(Number(progress) || 0, 100);
  const xpFill = document.getElementById("xp-fill");
  if (!xpFill) return;
  xpFill.style.width = `${progressValue}%`;
  if (progressValue >= 100) {
    xpFill.style.background = "linear-gradient(90deg, gold, orange)";
    xpFill.style.boxShadow = "0 0 18px rgba(255,215,0,.9)";
  } else if (progressValue >= 75) {
    xpFill.style.background = "linear-gradient(90deg, #7b1fa2, #ba68c8)";
    xpFill.style.boxShadow = "0 0 14px rgba(186,104,200,.8)";
  } else {
    xpFill.style.background = "linear-gradient(90deg, #2e7d32, #66bb6a)";
    xpFill.style.boxShadow = "0 0 10px rgba(76,175,80,.6)";
  }
}

function getLessonHomeworkLink(lesson = {}) {
  return String(
    lesson.hwLink ||
    lesson.hwlink ||
    lesson.hw_link ||
    lesson.homeworkLink ||
    lesson.homework_link ||
    lesson.homework ||
    lesson.hw ||
    lesson.dzLink ||
    lesson.dzlink ||
    lesson.dz_link ||
    lesson.dz ||
    lesson["ДЗ"] ||
    lesson["дз"] ||
    lesson["ДЗ ссылка"] ||
    lesson["дз ссылка"] ||
    ""
  ).trim();
}

function buildMaterialGroups(materials = []) {
  const filledGroups = [];
  const otherItems = [];
  const groupsByKey = new Map();

  materials.forEach(material => {
    const rawValue = material.sort || material.sorting || material.group || material.category || material["Сортировка"] || "";
    const trimmedValue = String(rawValue || "").trim();

    if (!trimmedValue) {
      otherItems.push(material);
      return;
    }

    const key = normalizeMaterialsSort(trimmedValue);
    if (!groupsByKey.has(key)) {
      const group = { key, label: trimmedValue, items: [] };
      groupsByKey.set(key, group);
      filledGroups.push(group);
    }

    groupsByKey.get(key).items.push(material);
  });

  if (otherItems.length) {
    filledGroups.push({ key: "__other", label: OTHER_MATERIALS_GROUP, items: otherItems });
  }

  return filledGroups;
}

function setMaterialsSortFilter(course, key) {
  selectedMaterialsSort[course] = key;
  renderCourseData();
}
window.setMaterialsSortFilter = setMaterialsSortFilter;

(function addProfileBadgeStyles(){
  if(document.getElementById("profile-badge-styles")) return;
  const style=document.createElement("style");style.id="profile-badge-styles";
  style.textContent=`.profile-badges{display:flex;justify-content:center;align-items:center;gap:7px;flex-wrap:wrap;max-width:290px;margin:12px auto 0}.profile-medal{display:grid;place-items:center;width:34px;height:34px;border-radius:50%;font-size:19px;background:linear-gradient(145deg,#fff,#e4efff);border:1px solid #ffffff;box-shadow:0 4px 12px rgba(27,91,157,.18)}.profile-badges-empty{font-size:11px;color:#71849a}.homework-inline-details{margin:12px auto 0;padding:12px;border:1px solid rgba(47,141,242,.16);border-radius:14px;background:rgba(239,247,255,.82);text-align:left;max-width:100%}.homework-inline-item+.homework-inline-item{border-top:1px solid rgba(47,141,242,.14);margin-top:10px;padding-top:10px}.homework-inline-item p{margin:7px 0;overflow-wrap:anywhere}.homework-inline-item small{display:block;color:#71849a;margin-top:5px}.homework-inline-feedback{color:#315d88}`;
  document.head.appendChild(style);
})();
function renderMaterialCard(material) {
  return `<div class="lesson-card">
    <strong>${escapeHtml(material.title)}</strong><br>
    <a href="${escapeAttr(material.link)}" target="_blank" rel="noopener" class="lesson-btn">Открыть</a>
  </div>`;
}

function toggleCompletedHomework(detailsId, button) {
  const panel = document.getElementById(detailsId);
  if (!panel) return;
  const opening = panel.hidden;
  panel.hidden = !opening;
  if (button) button.setAttribute("aria-expanded", opening ? "true" : "false");
}
window.toggleCompletedHomework = toggleCompletedHomework;

function renderCourseData() {
  const badgeBox = document.getElementById("profile-badges");
  if (badgeBox) {
    const badges = cabinetData?.badges || [];
    badgeBox.innerHTML = badges.length
      ? badges.map(b => {
          const key = String(b.key || b.badge_key || "");
          const file = key === "first_lesson" ? "first-lesson.svg"
            : key === "trial_lesson" ? "trial-lesson.svg"
            : key === "level_up" ? "level-up.svg" : "milestone.svg";
          const number = key.match(/^lessons_(\d+)$/)?.[1] || "";
          return `<span class="profile-medal" title="${escapeHtml(b.title)}" aria-label="${escapeHtml(b.title)}"><img src="badges/${file}" alt=""><b>${number}</b></span>`;
        }).join("")
      : '<span class="profile-badges-empty">Медали появятся с первыми уроками</span>';
  }
  if (!cabinetData) return;
  const course = getCurrentCourse();
  
  const lessons = document.getElementById("lessons-list");
  if (lessons) {
    const list = (cabinetData.lessons || []).filter(l => l.course === course);
    lessons.innerHTML = list.length
     ? list.map(l => {
          const materialLink = String(l.link || "").trim();
          const homeworkLink = getLessonHomeworkLink(l);
          const completed = Array.isArray(l.completedHomework) ? l.completedHomework : [];
          const detailsId = "completed-homework-" + String(l.id || l.num).replace(/[^a-zA-Z0-9_-]/g, "");
          const completedDetails = completed.map(hw => `
            <article class="homework-inline-item">
              <strong>${escapeHtml(hw.fileName || "Отправленный файл")}</strong>
              ${hw.url ? `<p><a href="${escapeAttr(hw.url)}" target="_blank" rel="noopener">Открыть файл</a></p>` : ""}
              ${hw.submittedAt ? `<small>Отправлено: ${escapeHtml(hw.submittedAt)}</small>` : ""}
              ${hw.comment ? `<p><strong>Комментарий ученика:</strong> ${escapeHtml(hw.comment)}</p>` : ""}
              ${hw.teacherFeedback ? `<p class="homework-inline-feedback"><strong>Комментарий преподавателя:</strong> ${escapeHtml(hw.teacherFeedback)}</p>` : `<p class="homework-inline-feedback muted">Комментарий преподавателя пока не добавлен.</p>`}
              <small class="muted">Статус: ${escapeHtml(hw.status || "На проверке")}</small>
            </article>`).join("");
          const actions = [
            materialLink ? `<a href="${escapeAttr(materialLink)}" target="_blank" rel="noopener" class="lesson-btn lesson-action-btn">Материалы</a>` : "",
            homeworkLink ? `<a href="${escapeAttr(homeworkLink)}" target="_blank" rel="noopener" class="lesson-btn lesson-action-btn">ДЗ</a>` : "",
            completed.length ? `<button type="button" class="lesson-btn lesson-action-btn completed-homework-toggle" aria-expanded="false" aria-controls="${escapeAttr(detailsId)}" onclick="toggleCompletedHomework('${escapeAttr(detailsId)}', this)">Сделанное ДЗ</button>` : "",
          ].filter(Boolean).join("");

          return `<div class="lesson-card">
          <strong>Урок ${escapeHtml(l.num)}</strong>
          <div class="lesson-actions">${actions || '<span style="opacity:.6">Ссылки пока не добавлены</span>'}</div>
          ${completed.length ? `<div id="${escapeAttr(detailsId)}" class="homework-inline-details" hidden>${completedDetails}</div>` : ""}
        </div>`;
        }).join("")
      : "<p>Нет доступных уроков.</p>";
  }

  const materials = document.getElementById("materials-list");
  if (materials) {
    const chips = document.getElementById("materials-sort-chips");
    const searchInput = document.getElementById("materials-search");
    const query = normalizeCourseName(searchInput?.value || "");
    const allMaterials = (cabinetData.materials || []).filter(m => m.course === course);
    const hasSorting = allMaterials.some(m => normalizeMaterialsSort(m.sort || m.sorting || m.group || m.category || m["Сортировка"] || ""));
    const groups = buildMaterialGroups(allMaterials);
    const availableKeys = groups.map(group => group.key);
    const selectedKey = availableKeys.includes(selectedMaterialsSort[course]) ? selectedMaterialsSort[course] : "all";
    selectedMaterialsSort[course] = selectedKey;

    if (chips) {
      chips.innerHTML = hasSorting
        ? [{ key: "all", label: "Все" }, ...groups].map(group => `
            <button
              type="button"
              class="materials-sort-chip${selectedKey === group.key ? " active" : ""}"
              onclick="setMaterialsSortFilter(decodeURIComponent('${encodeURIComponent(course)}'), decodeURIComponent('${encodeURIComponent(group.key)}'))"
            >${escapeHtml(group.label)}</button>`).join("")
        : "";
      chips.classList.toggle("hidden", !hasSorting);
    }

    if (!hasSorting) {
      const list = query
        ? allMaterials.filter(m => normalizeCourseName(m.title).includes(query))
        : allMaterials;
      materials.classList.add("lessons-grid");
      materials.innerHTML = list.length
        ? list.map(renderMaterialCard).join("")
        : `<p>${query ? "По этому запросу материалы не найдены." : "Материалы пока не добавлены."}</p>`;
      return;
    }

    const selectedGroup = groups.find(group => group.key === selectedKey);
    const visibleMaterials = selectedKey === "all" ? allMaterials : (selectedGroup?.items || []);
    const list = query
      ? visibleMaterials.filter(m => normalizeCourseName(m.title).includes(query))
      : visibleMaterials;

    materials.classList.add("lessons-grid");
    materials.innerHTML = list.length
      ? list.map(renderMaterialCard).join("")
      : `<p>${query ? "По этому запросу материалы не найдены." : "Материалы пока не добавлены."}</p>`;
  }

  const shop = document.getElementById("shop-items");
  if (shop) {
    const list = (cabinetData.shop || []).filter(s => s.course === course);
    const profileCoins = document.getElementById("coins")?.textContent;
    setText("shop-coins", profileCoins ?? cabinetData.user?.coins ?? 0);
    shop.innerHTML = list.length
      ? list.map((item, idx) => {
          const realIdx = cabinetData.shop.indexOf(item);
          return `<div class="shop-item">
            ${item.image ? `<div style="height:120px;display:flex;align-items:center;justify-content:center;margin-bottom:.5rem">
              <img src="${escapeAttr(item.image)}" alt="${escapeAttr(item.name)}" style="max-width:100%;max-height:100%;object-fit:contain">
            </div>` : ""}
            <h3>${escapeHtml(item.name)}</h3>
            <div class="price">${escapeHtml(item.price)} монет</div>
            <button class="buy-btn" onclick="confirmBuy('${escapeAttr(item.id)}', '${escapeAttr(item.name)}', ${Number(item.price) || 0})">Купить</button>
          </div>`;
        }).join("")
      : "<p>Магазин пуст.</p>";
  }
}

// ================= ЗАГРУЗКА ДОМАШНЕГО ЗАДАНИЯ =================
const MAX_HOMEWORK_UPLOAD_BYTES = 10 * 1024 * 1024;

function handleHomeworkFileChange(input) {
  const file = input?.files?.[0];
  const nameEl = document.getElementById("homework-file-name");
  if (!nameEl) return;
  if (!file) {
    nameEl.textContent = "";
    return;
  }
  if (file.size > MAX_HOMEWORK_UPLOAD_BYTES) {
    input.value = "";
    nameEl.textContent = "Файл больше 10 МБ. Пожалуйста, выберите файл меньшего размера.";
    return;
  }
  nameEl.textContent = file.name + " · " + (file.size / (1024 * 1024)).toFixed(2) + " МБ";
}
window.handleHomeworkFileChange = handleHomeworkFileChange;

async function submitHomework(event) {
  event.preventDefault();
  const form = document.getElementById("homework-upload-form");
  const courseSelect = document.getElementById("homework-course");
  const lessonInput = document.getElementById("homework-lesson");
  const commentInput = document.getElementById("homework-comment");
  const fileInput = document.getElementById("homework-file");
  const button = document.getElementById("homework-submit-btn");
  const status = document.getElementById("homework-upload-status");
  const file = fileInput?.files?.[0];
  const course = courseSelect?.value || "";

  if (!userId) {
    status.textContent = "Не удалось определить ученика. Перезагрузите кабинет.";
    return;
  }
  if (!course || !(cabinetData?.user?.courses || []).some(item => normalizeCourseName(item) === normalizeCourseName(course))) {
    status.textContent = "Выберите предмет, который привязан к вашему аккаунту.";
    courseSelect?.focus();
    return;
  }
  if (!lessonInput?.value.trim()) {
    status.textContent = "Укажите номер урока.";
    lessonInput?.focus();
    return;
  }
  if (!file) {
    status.textContent = "Прикрепите файл с домашним заданием.";
    return;
  }
  if (file.size > MAX_HOMEWORK_UPLOAD_BYTES) {
    status.textContent = "Файл больше 10 МБ. Выберите файл меньшего размера.";
    return;
  }

  button.disabled = true;
  status.textContent = "Загружаем файл…";
  try {
    const dataUrl = await new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result || ""));
      reader.onerror = () => reject(new Error("Не удалось прочитать файл."));
      reader.readAsDataURL(file);
    });
    const fileBase64 = dataUrl.split(",")[1];
    const response = await authorizedFetch(API_URL, {
      method: "POST",
      headers: { "Content-Type": "text/plain;charset=UTF-8" },
      body: JSON.stringify({
        action: "submit_homework",
        userId,
        course,
        lessonNum: lessonInput.value.trim(),
        text: commentInput?.value.trim() || "",
        fileName: file.name,
        fileBase64
      })
    });
    const result = await response.json();
    if (!result.success) throw new Error(result.error || "Не удалось отправить домашнее задание.");
    status.textContent = "Готово! Домашнее задание отправлено преподавателю.";
    form.reset();
    const fileNameEl = document.getElementById("homework-file-name");
    if (fileNameEl) fileNameEl.textContent = "";
    renderHomeworkCourseOptions();
    loadHomeworkHistory();
  } catch (err) {
    console.error(err);
    status.textContent = err.message || "Ошибка при отправке. Попробуйте ещё раз.";
  } finally {
    button.disabled = false;
  }
}
window.submitHomework = submitHomework;

async function loadHomeworkHistory() {
  const root = document.getElementById("homework-history-list");
  if (!root || !userId) return;
  root.innerHTML = '<p class="muted">Загружаем историю…</p>';
  try {
    const response = await authorizedFetch(API_URL, {
      method: "POST",
      headers: { "Content-Type": "text/plain;charset=UTF-8" },
      body: JSON.stringify({ action: "get_homework_history", userId })
    });
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || "Не удалось загрузить историю.");
    root.innerHTML = data.homework.length ? data.homework.map(item =>
      '<article class="homework-history-item"><div class="homework-history-head"><strong>' +
      escapeHtml(getCourseLabel(item.course)) + ' · урок ' + escapeHtml(item.lesson_number) +
      '</strong><span class="homework-history-status">' + escapeHtml(item.status) + '</span></div>' +
      '<p>' + escapeHtml(item.comment || "Комментарий не добавлен.") + '</p>' +
      (item.file_name ? '<p class="muted">Файл: ' + escapeHtml(item.file_name) + (item.status === "Проверено" ? ' · <a href="../api/student-homework-file.php?id=' + encodeURIComponent(item.id) + '" target="_blank" rel="noopener">Выполненное домашнее задание</a>' : '') + '</p>' : '') +
      (item.teacher_feedback ? '<div class="homework-feedback"><strong>Комментарий преподавателя:</strong><p>' + escapeHtml(item.teacher_feedback) + '</p></div>' : '') +
      '<small class="muted">' + escapeHtml(item.submitted_at || "") + '</small></article>'
    ).join("") : '<p class="muted">Вы ещё не отправляли домашние задания.</p>';
  } catch (error) {
    root.innerHTML = '<p class="muted">' + escapeHtml(error.message) + '</p>';
  }
}
window.loadHomeworkHistory = loadHomeworkHistory;


// ================= СЛОТЫ =================
function formatDate(dateStr) {
  if (dateStr instanceof Date) {
    return `${dateStr.getFullYear()}-${String(dateStr.getMonth() + 1).padStart(2, "0")}-${String(dateStr.getDate()).padStart(2, "0")}`;
  }

  const value = String(dateStr || "").trim();
  if (!value) return "";
  if (/^\d{1,2}[.\/-]\d{1,2}(?:[.\/-]\d{2,4})?$/.test(value)) return escapeHtml(value);

  const d = new Date(value);
  if (isNaN(d.getTime())) return escapeHtml(value);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

function stripDisplaySeconds(value = "") {
  return String(value || "").trim().replace(/(\b\d{1,2}[:.]\d{2})[:.]\d{2}(\b)/g, "$1");
}

function formatTime(timeStr) {
  if (timeStr instanceof Date) {
    return `${String(timeStr.getHours()).padStart(2, "0")}:${String(timeStr.getMinutes()).padStart(2, "0")}`;
  }

  const value = stripDisplaySeconds(timeStr);
  if (!value) return "";
  if (/^\d{1,2}[:.]\d{2}$/.test(value)) return escapeHtml(value);

  const d = new Date(value);
  if (isNaN(d.getTime())) return escapeHtml(value);
  return `${String(d.getHours()).padStart(2, "0")}:${String(d.getMinutes()).padStart(2, "0")}`;
}

async function loadSlots(course = getCurrentCourse()) {
  const container = document.getElementById("slots-container");
  if (!container) return;
  const requestId = ++slotsRequestId;
  const requestedCourse = course;
  container.innerHTML = "Загрузка слотов...";
  try {
    const res = await authorizedFetch(buildUrl({ action: "get_slots", userId, course: requestedCourse }));
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const data = await res.json();
    if (requestId !== slotsRequestId || requestedCourse !== getCurrentCourse()) return;
    if (!data.success) { container.textContent = data.error || "Ошибка загрузки слотов"; return; }
    const slots = data.slots || [];
    if (!slots.length) {
      container.textContent = "Нет доступных слотов";
      await loadGroupSlots(requestedCourse);
      return;
    }
    container.innerHTML = slots.map(slot => {
      const isFree = slot.status === "free";
      return `<div class="slot-item">
        <div class="slot-info">
          <strong class="slot-date">${formatDate(slot.date)}</strong>
          <span class="slot-time">${formatTime(slot.time)}</span>
        </div>
        ${isFree ? `<button class="slot-book-btn" onclick="bookSlot('${escapeAttr(slot.id)}','${escapeAttr(requestedCourse)}')">Записаться</button>` : '<span class="slot-status">Занято</span>'}
      </div>`;
    }).join("");
    await loadGroupSlots(requestedCourse);
  } catch (e) {
    if (requestId !== slotsRequestId) return;
    console.error(e); container.textContent = "Ошибка соединения";
  }
}

async function bookSlot(slotId, course = getCurrentCourse()) {
  if (!confirm("Записаться на этот слот?")) return;
  try {
    const res = await authorizedFetch(buildUrl({ action: "book_slot" }), { method: "POST", body: JSON.stringify({ action: "book_slot", slotId, course }) });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const data = await res.json();
    if (data.success) {
      alert("✅ Вы записались!");
      await loadSlots(course);
      if (normalizeCourseName(course) === normalizeCourseName(getCurrentCourse())) await loadCabinet();
    } else {
      alert("❌ " + (data.error || "Не удалось записаться"));
      await loadSlots(course);
    }
  } catch (e) { console.error(e); alert("❌ Ошибка соединения"); }
}

async function loadGroupSlots(course = getCurrentCourse()) {
  const container = document.getElementById("group-slots-container");
  if (!container) return;
  const requestId = ++groupSlotsRequestId;
  const requestedCourse = course;
  container.innerHTML = "Загрузка...";
  try {
    const res = await authorizedFetch(buildUrl({ action: "get_group_slots", userId, course: requestedCourse }));
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const data = await res.json();
    if (requestId !== groupSlotsRequestId || requestedCourse !== getCurrentCourse()) return;
    if (!data.success) { container.textContent = data.error || "Ошибка загрузки"; return; }
    const slots = data.slots || [];
    if (!slots.length) { container.textContent = "Нет групповых занятий"; return; }
    container.innerHTML = slots.map(slot => {
      const capacity = Number(slot.capacity) || 0;
      const bookedCount = Number(slot.bookedCount) || 0;
      const available = capacity - bookedCount > 0;
      return `<div class="slot-item">
        <div class="slot-info">
          <strong class="slot-date">${escapeHtml(slot.title)}</strong>
          <span class="slot-time">${formatDate(slot.date)} · ${formatTime(slot.time)}</span>
        </div>
        ${available ? `<button class="slot-book-btn" onclick="bookGroupSlot('${escapeAttr(slot.id)}','${escapeAttr(requestedCourse)}')">Записаться · ${bookedCount}/${capacity}</button>` : `<span class="slot-status">Мест нет · ${capacity}/${capacity}</span>`}
      </div>`;
    }).join("");
  } catch (e) {
    if (requestId !== groupSlotsRequestId) return;
    console.error(e); container.textContent = "Ошибка соединения";
  }
}

async function bookGroupSlot(slotId, course = getCurrentCourse()) {
  if (!confirm("Записаться на групповое занятие?")) return;
  try {
    const res = await authorizedFetch(buildUrl({ action: "book_group_slot" }), { method: "POST", body: JSON.stringify({ action: "book_group_slot", slotId, course }) });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const data = await res.json();
    if (data.success) {
      alert("✅ Вы записались!");
      await loadGroupSlots(course);
      if (normalizeCourseName(course) === normalizeCourseName(getCurrentCourse())) await loadCabinet();
    } else {
      alert("❌ " + (data.error || "Не удалось записаться"));
      await loadGroupSlots(course);
    }
  } catch (e) { console.error(e); alert("❌ Ошибка соединения"); }
}

// ================= SHOP =================
async function buyItem(itemId) {
  try {
    const res = await authorizedFetch(buildUrl({ action: "buy_item" }), { method: "POST", body: JSON.stringify({ action: "buy_item", itemId, course: getCurrentCourse() }) });
    const data = await res.json();
    if (data.success) {
      alert("✅ Куплено!");
      await loadCabinet();
    } else {
      alert("❌ " + (data.error || "Не удалось купить"));
    }
  } catch (e) {
    alert("❌ Ошибка соединения");
  }
}


// ===== SUPPORT =====
function updateSupportButtonState(isOpen) {
  const button = document.getElementById("support-btn");
  if (!button) return;
  button.textContent = isOpen ? "×" : "?";
  button.setAttribute("aria-label", isOpen ? "Закрыть чат" : "Открыть чат");
  button.setAttribute("aria-expanded", String(isOpen));
}

function toggleSupport() {
  const chat = document.getElementById("support-chat");
  chat?.classList.toggle("hidden");
  const isOpen = !chat?.classList.contains("hidden");
  updateSupportButtonState(Boolean(isOpen));
  if (isOpen) loadSupport();
}

async function loadSupport() {
  const container = document.getElementById("support-messages");
  if (!container || !userId) return;
  try {
    const res = await authorizedFetch(buildUrl({ action: "get_support", userId }));
    const data = await res.json();
    const messages = data.messages || [];
    container.innerHTML = messages.length
      ? messages.map(m => `<div style="margin-bottom:10px;padding:8px;border-radius:8px;background:#f1f8e9">
          <strong>Вы:</strong><br>${escapeHtml(m.question)}<br>
          ${m.answer ? `<div style="margin-top:6px;background:#e8f5e9;padding:6px;border-radius:6px"><strong>Ответ:</strong><br>${escapeHtml(m.answer)}</div>` : '<div style="margin-top:6px;font-style:italic;color:gray">Ожидает ответа...</div>'}
        </div>`).join("")
      : '<div style="opacity:.6">Сообщений пока нет</div>';
  } catch (e) {
    console.error(e);
    container.textContent = "Ошибка загрузки поддержки";
  }
}

async function sendSupport() {
  const input = document.getElementById("support-input");
  const text = input?.value.trim();
  if (!text) return;
  try {
    const res = await authorizedFetch(buildUrl({ action: "send_support" }), { method: "POST", body: JSON.stringify({ action: "send_support", text }) });
    const data = await res.json();
    if (!data.success) throw new Error(data.error || "Не удалось отправить вопрос");
    input.value = "";
    loadSupport();
  } catch (e) {
    alert("❌ " + e.message);
  }
}

// ================= INIT =================
window.addEventListener("DOMContentLoaded", () => {
   document.addEventListener("click", unlockNotificationSound, { once: true });
   loadData();
 });
