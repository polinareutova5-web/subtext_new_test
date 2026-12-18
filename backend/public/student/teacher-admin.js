/* Structured teacher management controls; all writes are authorized by the PHP API. */
const teacherAdminBaseLoadTab = window.loadTab;

window.loadTab = async function () {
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
