/* Structured teacher management controls; all writes are authorized by the PHP API. */
const teacherAdminBaseLoadTab = window.loadTab;

window.loadTab = async function () {
  if (activeTab === "student-management") { await teacherRenderStudentManagement(); return; }
  if (activeTab === "admin") { await teacherRenderAdmin(); return; }
  if (activeTab === "orders") {
    document.getElementById("section-title").textContent = "Заказы учеников";
    const root = document.getElementById("content");
    root.innerHTML = '<div class="empty">Загружаем заказы…</div>';
    try {
      const data = await api("teacher_get_orders", {course: course()});
      root.innerHTML = data.orders.length ? data.orders.map(o =>
        '<article class="item"><h3>' + esc(o.item_title) + '</h3><p>' + esc(o.display_name) +
        ' · ID ' + esc(o.student_id) + ' · ' + esc(o.course) + '</p><small>' +
        esc(o.price) + ' монет · ' + esc(o.created_at) + ' · ' + esc(o.status) +
        '</small><button data-order-id="' + esc(o.id) + '" data-order-status="' + esc(o.status) + '">Изменить статус</button></article>'
      ).join("") : '<div class="empty">Заказов пока нет.</div>';
      root.querySelectorAll("[data-order-id]").forEach(b => b.addEventListener("click", () => teacherChangeOrder(b.dataset.orderId, b.dataset.orderStatus)));
    } catch (e) { root.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; }
    return;
  }

  await teacherAdminBaseLoadTab();

  if (activeTab === "content") {
    const root = document.getElementById("content");
    try {
      const data = await api("teacher_get_content", {course: course()});
      const sections = [
        ["Уроки", "lesson", data.lessons, x => x.lesson_number + " · " + (x.title || "Без названия")],
        ["Материалы", "material", data.materials, x => x.title],
        ["Магазин", "shop", data.shop, x => x.title + " · " + x.price + " мон."],
        ["Достижения", "achievement", data.achievements, x => x.title]
      ];
      const cache = {};
      root.innerHTML = sections.map(s => {
        const title = s[0], type = s[1], rows = s[2], label = s[3];
        return '<h3>' + title + ' <button data-add-type="' + type + '">+ Добавить</button></h3>' +
          (rows.length ? rows.map(item => {
            cache[item.id] = item;
            return '<article class="item"><span>' + esc(label(item)) + '</span><div class="toolbar">' +
              '<button data-edit-type="' + type + '" data-edit-id="' + esc(item.id) + '">Изменить</button>' +
              '<button class="danger" data-delete-type="' + type + '" data-delete-id="' + esc(item.id) + '">Удалить</button>' +
              '</div></article>';
          }).join("") : '<div class="muted">Нет записей.</div>');
      }).join("");
      root.querySelectorAll("[data-add-type]").forEach(b => b.addEventListener("click", () => teacherEditContent(b.dataset.addType, null, {})));
      root.querySelectorAll("[data-edit-id]").forEach(b => b.addEventListener("click", () => teacherEditContent(b.dataset.editType, b.dataset.editId, cache[b.dataset.editId] || {})));
      root.querySelectorAll("[data-delete-id]").forEach(b => b.addEventListener("click", () => teacherDeleteContent(b.dataset.deleteType, b.dataset.deleteId)));
    } catch (e) { root.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; }
  }

  if (activeTab === "schedule") {
    const root = document.getElementById("content");
    const toolbar = document.createElement("div");
    toolbar.className = "toolbar";
    toolbar.style.marginBottom = "16px";
    toolbar.innerHTML = '<button id="add-individual-slot">+ Индивидуальный слот</button><button id="add-group-slot">+ Групповое занятие</button>';
    root.prepend(toolbar);
    document.getElementById("add-individual-slot").addEventListener("click", () => teacherAddSlot(false));
    document.getElementById("add-group-slot").addEventListener("click", () => teacherAddSlot(true));
  }

  if (activeTab === "students") {
    const root = document.getElementById("content");
    try {
      const data = await api("teacher_get_students", {course: course()});
      const rows = root.querySelectorAll("tbody tr");
      const header = root.querySelector("thead tr");
      if (header && !header.querySelector("[data-action-heading]")) {
        const th = document.createElement("th"); th.dataset.actionHeading = "1"; th.textContent = "Действия"; header.appendChild(th);
      }
      rows.forEach((row, index) => {
        const student = data.students[index];
        if (!student) return;
        const cell = document.createElement("td");
        const button = document.createElement("button");
        button.textContent = "Изменить прогресс";
        button.addEventListener("click", () => teacherEditProgress(student));
        cell.appendChild(button); row.appendChild(cell);
      });
    } catch (_) {}
  }
};

window.teacherEditProgress = async function (student) {
  const progress = prompt("Прогресс по предмету (0–100):", student.progress ?? 0); if (progress === null) return;
  const level = prompt("Уровень:", student.level || ""); if (level === null) return;
  const schoolRank = prompt("Место по школе (число, можно оставить пустым):", student.school_rank || ""); if (schoolRank === null) return;
  const schoolTopText = prompt("Текст рейтинга (необязательно):", student.school_top_text || ""); if (schoolTopText === null) return;
  try {
    await api("teacher_update_progress", {course: course(), studentProfileId: student.id, progress: Number(progress), level, schoolRank, schoolTopText});
    await loadTab();
  } catch (e) { alert(e.message); }
};

window.teacherAddSlot = async function (isGroup) {
  const date = prompt("Дата (ГГГГ-ММ-ДД):"); if (!date) return;
  const time = prompt("Время (ЧЧ:ММ):"); if (!time) return;
  try {
    if (isGroup) {
      const title = prompt("Название группового занятия:"); if (!title) return;
      const capacity = prompt("Количество мест:", "2"); if (capacity === null) return;
      await api("teacher_save_group_slot", {course: course(), date, time, title, capacity: Number(capacity)});
    } else {
      const contact = prompt("Контакт или комментарий (необязательно):") || "";
      await api("teacher_save_individual_slot", {course: course(), date, time, contact});
    }
    await loadTab();
  } catch (e) { alert(e.message); }
};

window.teacherEditContent = async function (type, id, old) {
  const payload = {course: course()}; if (id) payload.id = id;
  let action;
  if (type === "lesson") {
    const lessonNumber = prompt("Номер урока:", old.lesson_number || ""); if (lessonNumber === null) return;
    const title = prompt("Название урока:", old.title || ""); if (title === null) return;
    const lessonUrl = prompt("Ссылка на урок:", old.lesson_url || ""); if (lessonUrl === null) return;
    const homeworkUrl = prompt("Ссылка на ДЗ (необязательно):", old.homework_url || ""); if (homeworkUrl === null) return;
    Object.assign(payload, {lessonNumber, title, lessonUrl, homeworkUrl}); action = "teacher_save_lesson";
  } else if (type === "material") {
    const title = prompt("Название материала:", old.title || ""); if (title === null) return;
    const url = prompt("Ссылка:", old.url || ""); if (url === null) return;
    const category = prompt("Категория:", old.category || ""); if (category === null) return;
    Object.assign(payload, {title, url, category}); action = "teacher_save_material";
  } else if (type === "shop") {
    const title = prompt("Название товара:", old.title || ""); if (title === null) return;
    const price = prompt("Цена в монетах:", old.price ?? "0"); if (price === null) return;
    const description = prompt("Описание:", old.description || ""); if (description === null) return;
    const imageUrl = prompt("Ссылка на изображение:", old.image_url || ""); if (imageUrl === null) return;
    Object.assign(payload, {title, price: Number(price), description, imageUrl, isActive: true}); action = "teacher_save_shop_item";
  } else if (type === "achievement") {
    const title = prompt("Название достижения:", old.title || ""); if (title === null) return;
    const description = prompt("Описание:", old.description || ""); if (description === null) return;
    const imageUrl = prompt("Ссылка на изображение:", old.image_url || ""); if (imageUrl === null) return;
    Object.assign(payload, {title, description, imageUrl}); action = "teacher_save_achievement";
  }
  try { await api(action, payload); await loadTab(); }
  catch (e) { alert(e.message); }
};

window.teacherDeleteContent = async function (type, id) {
  if (!confirm("Удалить эту запись?")) return;
  const actions = {lesson:"teacher_save_lesson", material:"teacher_save_material", shop:"teacher_save_shop_item", achievement:"teacher_save_achievement"};
  try { await api(actions[type], {course: course(), id, operation: "delete"}); await loadTab(); }
  catch (e) { alert(e.message); }
};

window.teacherChangeOrder = async function (id, current) {
  const status = prompt("Новый статус: Новый / В обработке / Готов к выдаче / Выполнен / Отменён", current);
  if (status === null) return;
  try { await api("teacher_update_order", {course: course(), orderId: id, status}); await loadTab(); }
  catch (e) { alert(e.message); }
};


window.showAdminCredential = function (title, login, password) {
  const target = document.getElementById("admin-result") || document.getElementById("student-management-result");
  if (!target) return;
  const box = document.createElement("div");
  box.className = "credential-note";
  const heading = document.createElement("strong");
  heading.textContent = title + " — сохраните данные сейчас";
  const loginLine = document.createElement("p");
  loginLine.textContent = "Логин: " + login;
  const pass = document.createElement("code");
  pass.textContent = password;
  const hint = document.createElement("p");
  hint.className = "admin-hint";
  hint.textContent = "Это временный пароль. При первом входе система попросит заменить его. Повторно показать этот пароль будет невозможно.";
  const copy = document.createElement("button");
  copy.type = "button";
  copy.textContent = "Скопировать пароль";
  copy.addEventListener("click", async () => {
    try { await navigator.clipboard.writeText(password); copy.textContent = "Скопировано"; }
    catch (_) { const range = document.createRange(); range.selectNodeContents(pass); const selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range); copy.textContent = "Выделите пароль и скопируйте"; }
  });
  box.append(heading, loginLine, pass, hint, copy);
  target.replaceChildren(box);
};


window.teacherRenderStudentManagement = async function () {
  const root = document.getElementById("content");
  document.getElementById("section-title").textContent = "Управление учениками";
  root.innerHTML = '<div class="empty">Загружаем список учеников…</div>';
  try {
    const data = await api("teacher_admin_get_overview");
    const courseChecks = (selected = [], name = "studentCourse") => data.courses.map(c =>
      '<label><input type="checkbox" name="' + name + '" value="' + esc(c.code) + '"' +
      (selected.includes(c.code) ? ' checked' : '') + '> ' + esc(c.name) + '</label>'
    ).join("");
    const rows = data.students.map(s => {
      const chosen = String(s.course_codes || "").split(",").filter(Boolean);
      return '<article class="admin-list-item">' +
        '<div class="welcome"><div><strong>' + esc(s.display_name) + '</strong> <span class="status">ID: ' + esc(s.legacy_id) + '</span>' +
        '<div class="admin-hint">' + esc(s.courses || "Предметы не назначены") + ' · Монеты: ' + esc(s.coins ?? 0) + ' · Осталось уроков: ' + esc(s.lessons_remaining ?? "не указано") + (Number(s.is_active) ? "" : " · архивирован") + '</div></div>' +
        '<div class="toolbar"><button type="button" data-edit-student="' + esc(s.id) + '">Изменить</button>' +
        '<button type="button" data-reset-student="' + esc(s.id) + '">Сбросить пароль</button>' +
        (Number(s.is_active) ? '<button type="button" class="danger" data-archive-student="' + esc(s.id) + '">Удалить из активных</button>' :
        '<button type="button" data-restore-student="' + esc(s.id) + '">Восстановить</button>') + '</div></div>' +
        '<details><summary>Изменить предметы</summary><form class="student-course-form admin-form" data-student-courses="' + esc(s.id) + '">' +
        '<div class="course-checks">' + courseChecks(chosen, "courseCode") + '</div><button type="submit">Сохранить предметы</button></form></details></article>';
    }).join("");
    root.innerHTML = '<div id="student-management-result"></div>' +
      '<section class="admin-section"><h3>Создать личный кабинет ученика</h3>' +
      '<p class="admin-hint">Система создаст логин и временный пароль. При первом входе ученик задаст постоянный пароль.</p>' +
      '<form id="teacher-create-student-form" class="admin-form">' +
      '<label>ID ученика (логин)</label><input name="legacyId" required maxlength="100" placeholder="Например, 1042">' +
      '<label>Имя ученика</label><input name="displayName" required maxlength="190" placeholder="Имя Фамилия">' +
      '<label>Предметы</label><div class="course-checks">' + courseChecks() + '</div>' +
      '<button type="submit" ' + (data.courses.length ? "" : "disabled") + '>Создать кабинет</button></form></section>' +
      '<section class="admin-section"><h3>Все ученики (' + data.students.length + ')</h3>' +
      '<div class="admin-list">' + (rows || '<p class="admin-hint">Пока нет учеников. Создай первый кабинет выше.</p>') + '</div></section>';
    document.getElementById("teacher-create-student-form").addEventListener("submit", async e => {
      e.preventDefault(); const f = new FormData(e.currentTarget);
      const courseCodes = [...e.currentTarget.querySelectorAll('input[name="studentCourse"]:checked')].map(x => x.value);
      try {
        const result = await api("teacher_admin_create_student", {legacyId:f.get("legacyId"),displayName:f.get("displayName"),courseCodes});
        await teacherRenderStudentManagement();
        showAdminCredential("Кабинет ученика создан", result.student.legacyId, result.temporaryPassword);
      } catch (error) { alert(error.message); }
    });
    root.querySelectorAll("[data-edit-student]").forEach(button => button.addEventListener("click", async () => {
      const student = data.students.find(s => s.id === button.dataset.editStudent); if (!student) return;
      const legacyId = prompt("Логин / ID ученика:", student.legacy_id); if (legacyId === null) return;
      const displayName = prompt("Имя ученика:", student.display_name); if (displayName === null) return;
      const coins = prompt("Баланс монет:", student.coins ?? 0); if (coins === null) return;
      const lessonsRemaining = prompt("Осталось уроков (пусто — не указано):", student.lessons_remaining ?? ""); if (lessonsRemaining === null) return;
      try {
        const courseCodes = [...root.querySelectorAll('form[data-student-courses="' + student.id + '"] input:checked')].map(x => x.value);
        await api("teacher_admin_update_student", {studentId:student.id,legacyId,displayName,coins:Number(coins),lessonsRemaining,courseCodes});
        await teacherRenderStudentManagement();
      } catch (error) { alert(error.message); }
    }));
    root.querySelectorAll(".student-course-form").forEach(form => form.addEventListener("submit", async e => {
      e.preventDefault(); const studentId = form.dataset.studentCourses;
      const courseCodes = [...form.querySelectorAll('input:checked')].map(x => x.value);
      const student = data.students.find(s => s.id === studentId);
      try {
        await api("teacher_admin_update_student", {studentId,legacyId:student.legacy_id,displayName:student.display_name,coins:Number(student.coins ?? 0),lessonsRemaining:student.lessons_remaining ?? "",courseCodes});
        await teacherRenderStudentManagement();
      } catch (error) { alert(error.message); }
    }));
    root.querySelectorAll("[data-archive-student]").forEach(button => button.addEventListener("click", async () => {
      const student = data.students.find(s => s.id === button.dataset.archiveStudent); if (!student) return;
      if (!confirm("Убрать кабинет ученика «" + student.display_name + "» из активных? Ученик больше не сможет войти. История занятий и записи сохранятся, кабинет можно восстановить.")) return;
      try { await api("teacher_admin_delete_student", {studentId:student.id}); await teacherRenderStudentManagement(); }
      catch (error) { alert(error.message); }
    }));
    root.querySelectorAll("[data-restore-student]").forEach(button => button.addEventListener("click", async () => {
      if (!confirm("Восстановить доступ ученика?")) return;
      try { await api("teacher_admin_restore_student", {studentId:button.dataset.restoreStudent}); await teacherRenderStudentManagement(); }
      catch (error) { alert(error.message); }
    }));
    root.querySelectorAll("[data-reset-student]").forEach(button => button.addEventListener("click", async () => {
      const student = data.students.find(s => s.id === button.dataset.resetStudent); if (!student) return;
      if (!confirm("Создать новый временный пароль для «" + student.display_name + "»? Старые сессии будут завершены.")) return;
      try {
        const result = await api("teacher_admin_reset_student_password", {studentId:student.id});
        showAdminCredential("Пароль ученика сброшен", student.legacy_id, result.temporaryPassword);
      } catch (error) { alert(error.message); }
    }));
  } catch (error) {
    root.innerHTML = '<p class="error">' + esc(error.message) + '</p>';
  }
};

window.teacherRenderAdmin = async function () {
  const root = document.getElementById("content");
  document.getElementById("section-title").textContent = "Администрирование Subtext";
  root.innerHTML = '<div class="empty">Загружаем управление…</div>';
  try {
    const data = await api("teacher_admin_get_overview");
    const courseChecks = (name) => data.courses.map(c =>
      '<label><input type="checkbox" name="' + name + '" value="' + esc(c.code) + '"> ' + esc(c.name) + '</label>'
    ).join("");
    const studentOptions = data.students.map(s =>
      '<option value="' + esc(s.id) + '">' + esc(s.display_name) + ' · ID ' + esc(s.legacy_id) + '</option>'
    ).join("");
    const courseOptions = data.courses.map(c =>
      '<option value="' + esc(c.code) + '">' + esc(c.name) + '</option>'
    ).join("");
    const students = data.students.map(s =>
      '<div class="admin-list-item"><strong>' + esc(s.display_name) + '</strong> <span class="status">' + esc(s.legacy_id) + '</span><div class="admin-hint">' + esc(s.courses || "Предметы не назначены") + (Number(s.is_active) ? "" : " · отключён") + '</div></div>'
    ).join("");
    const teachers = data.teachers.map(t => {
      const active = Number(t.account_active ?? t.is_active) && Number(t.is_active);
      const isOwner = t.role === "owner" || t.account_type === "owner";
      const canManageStaff = window.teacherAccountType === "owner";
      const actions = (isOwner || !canManageStaff) ? "" : (active
        ? '<button type="button" data-reset-teacher="' + esc(t.id) + '">Сбросить пароль</button><button type="button" class="danger" data-deactivate-teacher="' + esc(t.id) + '">Отключить</button>'
        : '<button type="button" data-restore-teacher="' + esc(t.id) + '">Восстановить доступ</button>');
      return '<div class="admin-list-item"><strong>' + esc(t.display_name) + '</strong> <span class="status">' + esc(t.role) + '</span><div class="admin-hint">Логин: ' + esc(t.legacy_login || "—") + ' · ' + esc(t.courses || "Нет назначенных предметов") + (active ? "" : " · отключён") + '</div><div class="admin-toolbar">' + actions + '</div></div>';
    }).join("");
    root.innerHTML = `
      <div id="admin-result"></div>
      <div class="admin-grid">
        <section class="admin-section">
          <h3>Новый предмет</h3>
          <p class="admin-hint">Добавляй сюда предметы, которых пока нет в списке. После создания они появятся в кабинетах и при назначении ученикам.</p>
          <form id="admin-course-form" class="admin-form">
            <label>Системный код (например, chemistry2)</label><input name="code" required pattern="[a-z][a-z0-9_-]{1,63}" placeholder="chemistry2">
            <label>Название для кабинета</label><input name="name" required maxlength="120" placeholder="Химия — дополнительный курс">
            <button type="submit">Создать предмет</button>
          </form>
        </section>
        <section class="admin-section">
          <h3>Добавить ученика</h3>
          <p class="admin-hint">Ученик получит логин по своему ID и временный пароль. При первом входе он задаст собственный пароль.</p>
          <form id="admin-student-form" class="admin-form">
            <label>ID ученика (будет логином)</label><input name="legacyId" required maxlength="100" placeholder="Например, 1042">
            <label>Имя ученика</label><input name="displayName" required maxlength="190" placeholder="Имя Фамилия">
            <label>Предметы</label><div class="course-checks">${courseChecks("studentCourse") || '<span class="admin-hint">Сначала добавьте предмет.</span>'}</div>
            <button type="submit" ${data.courses.length ? "" : "disabled"}>Создать ученика</button>
          </form>
        </section>
        <section class="admin-section">
          <h3>Назначить предмет существующему ученику</h3>
          <form id="admin-enrol-form" class="admin-form">
            <label>Ученик</label><select name="studentId" required>${studentOptions}</select>
            <label>Предмет</label><select name="courseCode" required>${courseOptions}</select>
            <button type="submit" ${data.students.length && data.courses.length ? "" : "disabled"}>Назначить предмет</button>
          </form>
          <p class="admin-hint">Повторное назначение не создаёт дубликат связи.</p>
        </section>
        <section class="admin-section">
          <h3>Создать преподавателя</h3>
          <p class="admin-hint">Логин можно сделать удобным: имя, фамилия или рабочий email. Временный пароль будет показан один раз.</p>
          <form id="admin-teacher-form" class="admin-form">
            <label>Логин</label><input name="login" required maxlength="190" placeholder="teacher.name">
            <label>Имя преподавателя</label><input name="displayName" required maxlength="190" placeholder="Имя Фамилия">
            <label>Уровень доступа</label><select name="role"><option value="teacher">Преподаватель</option>${window.teacherAccountType === "owner" ? '<option value="admin">Администратор</option>' : ""}</select>
            <label>Предметы преподавателя</label><div class="course-checks">${courseChecks("teacherCourse")}</div>
            <button type="submit">Создать аккаунт</button>
          </form>
        </section>
      </div>
      <section class="admin-section"><h3>Предметы в системе</h3><div class="admin-list">${data.courses.map(c => '<div class="admin-list-item"><strong>' + esc(c.name) + '</strong> <span class="status">' + esc(c.code) + '</span></div>').join("") || '<p class="admin-hint">Пока нет предметов.</p>'}</div></section>
      <div class="admin-grid">
        <section class="admin-section"><h3>Ученики (${data.students.length})</h3><div class="admin-list">${students || '<p class="admin-hint">Учеников пока нет.</p>'}</div></section>
        <section class="admin-section"><h3>Преподаватели (${data.teachers.length})</h3><div class="admin-list">${teachers || '<p class="admin-hint">Аккаунты преподавателей ещё не созданы.</p>'}</div></section>
      </div>`;
    document.getElementById("admin-course-form").addEventListener("submit", async e => {
      e.preventDefault(); const f = new FormData(e.currentTarget);
      try { await api("teacher_admin_create_course", {code:f.get("code"),name:f.get("name")}); await teacherRenderAdmin(); }
      catch (error) { alert(error.message); }
    });
    document.getElementById("admin-student-form").addEventListener("submit", async e => {
      e.preventDefault(); const f = new FormData(e.currentTarget);
      const courseCodes = [...e.currentTarget.querySelectorAll('input[name="studentCourse"]:checked')].map(x=>x.value);
      try {
        const result = await api("teacher_admin_create_student", {legacyId:f.get("legacyId"),displayName:f.get("displayName"),courseCodes});
        await teacherRenderAdmin(); showAdminCredential("Аккаунт ученика создан", result.student.legacyId, result.temporaryPassword);
      } catch (error) { alert(error.message); }
    });
    document.getElementById("admin-enrol-form").addEventListener("submit", async e => {
      e.preventDefault(); const f = new FormData(e.currentTarget);
      try { await api("teacher_admin_enroll_student", {studentId:f.get("studentId"),courseCode:f.get("courseCode")}); await teacherRenderAdmin(); }
      catch (error) { alert(error.message); }
    });
    root.querySelectorAll("[data-reset-teacher]").forEach(button => button.addEventListener("click", async () => {
      const teacher = data.teachers.find(t => t.id === button.dataset.resetTeacher); if (!teacher) return;
      if (!confirm("Создать новый временный пароль для преподавателя «" + teacher.display_name + "»? Его текущие сеансы будут завершены.")) return;
      try {
        const result = await api("teacher_admin_reset_teacher_password", {teacherId:teacher.id});
        showAdminCredential("Пароль преподавателя сброшен", teacher.legacy_login, result.temporaryPassword);
      } catch (error) { alert(error.message); }
    }));
    root.querySelectorAll("[data-deactivate-teacher]").forEach(button => button.addEventListener("click", async () => {
      const teacher = data.teachers.find(t => t.id === button.dataset.deactivateTeacher); if (!teacher) return;
      if (!confirm("Отключить аккаунт преподавателя «" + teacher.display_name + "»? Он не сможет войти, но история занятий сохранится.")) return;
      try { await api("teacher_admin_set_teacher_active", {teacherId:teacher.id,active:false}); await teacherRenderAdmin(); }
      catch (error) { alert(error.message); }
    }));
    root.querySelectorAll("[data-restore-teacher]").forEach(button => button.addEventListener("click", async () => {
      const teacher = data.teachers.find(t => t.id === button.dataset.restoreTeacher); if (!teacher) return;
      if (!confirm("Восстановить доступ преподавателя «" + teacher.display_name + "»?")) return;
      try { await api("teacher_admin_set_teacher_active", {teacherId:teacher.id,active:true}); await teacherRenderAdmin(); }
      catch (error) { alert(error.message); }
    }));
    document.getElementById("admin-teacher-form").addEventListener("submit", async e => {
      e.preventDefault(); const f = new FormData(e.currentTarget);
      const courseCodes = [...e.currentTarget.querySelectorAll('input[name="teacherCourse"]:checked')].map(x=>x.value);
      try {
        const result = await api("teacher_admin_create_teacher", {login:f.get("login"),displayName:f.get("displayName"),role:f.get("role"),courseCodes});
        await teacherRenderAdmin(); showAdminCredential("Аккаунт преподавателя создан", result.teacher.login, result.temporaryPassword);
      } catch (error) { alert(error.message); }
    });
  } catch (error) {
    root.innerHTML = '<p class="error">' + esc(error.message) + '</p>';
  }
};
