/* Structured teacher management controls; all writes are authorized by the PHP API. */
const teacherAdminBaseLoadTab = window.loadTab;

async function refreshOrdersBadge(){const badge=document.getElementById("orders-new-indicator");if(!badge)return;try{const d=await api("teacher_get_orders",{course:course()});const count=(d.orders||[]).filter(o=>String(o.status).toLocaleLowerCase("ru")==="новый").length;badge.hidden=count===0;badge.textContent=count>9?"9+":String(count);badge.setAttribute("aria-label",count+" новых заказов");}catch(e){badge.hidden=true;}}
async function refreshSupportBadge(){const badge=document.getElementById("support-new-indicator");if(!badge)return;try{const d=await api("teacher_get_support");const count=(d.messages||[]).filter(m=>String(m.recipient_status)==="new").length;badge.hidden=count===0;badge.textContent=count>9?"9+":String(count);badge.setAttribute("aria-label",count+" новых обращений");}catch(e){badge.hidden=true;}}
window.loadTab = async function () {
  refreshOrdersBadge();
  refreshSupportBadge();
  if (activeTab === "student-management") { await teacherRenderStudentManagement(); return; }
  if (activeTab === "admin") { await teacherRenderAdmin(); return; }
  if (activeTab === "schedule") {
    const root = document.getElementById("content");
    document.getElementById("section-title").textContent = "Расписание";
    root.innerHTML = '<div class="empty">Загружаем расписание…</div>';
    try { await teacherRenderScheduleCalendar(root); }
    catch (error) { root.innerHTML = '<p class="error">Не удалось загрузить календарь: ' + esc(error.message) + '</p>'; }
    return;
  }
  if (activeTab === "homework") {
    const root = document.getElementById("content");
    document.getElementById("section-title").textContent = "Домашние задания";
    root.innerHTML = '<div class="empty">Загружаем работы…</div>';
    try {
      const data = await api("teacher_get_homework", {course:course()});
      const pending = (data.homework || []).filter(h => h.status === "На проверке");
      const reviewed = (data.homework || []).filter(h => ["Проверено","Не принято"].includes(h.status));
      if(!document.getElementById("homework-admin-styles")){const style=document.createElement("style");style.id="homework-admin-styles";style.textContent=".homework-admin-card{padding:20px 22px;margin:12px 0;border:1px solid #e6ebe6;border-radius:17px;background:#fff;box-shadow:0 5px 18px rgba(48,66,54,.045)}.homework-card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}.homework-card-head h3{margin:8px 0 4px;color:#344b43}.homework-card-meta{color:#7b8980;font-size:12px}.homework-card-comment{margin:12px 0;padding:12px 14px;border-radius:11px;background:#f7f9f6;color:#4f6255;white-space:pre-wrap}.homework-card-file{display:inline-flex;align-items:center;justify-content:center;gap:6px;margin:5px 0 8px;padding:9px 14px;border:1px solid #d8e7da;border-radius:10px;background:#eef6ef;color:#315b43;text-decoration:none;font-weight:600;transition:background .18s ease,border-color .18s ease}.homework-card-file:hover{background:#e2f0e4;border-color:#bdd8c1}.homework-card-filename{display:block;margin:0 0 10px;color:#7b8980;font-size:12px}.homework-admin-card textarea{width:100%;min-height:74px;margin:8px 0 12px}.homework-card-actions{display:flex;gap:9px;flex-wrap:wrap;justify-content:flex-end}.homework-section-title{display:flex;align-items:center;gap:10px;margin:22px 0 10px;color:#344b43}.homework-section-title:first-child{margin-top:0}.homework-count{font-size:12px;color:#748278;background:#f0f4ef;border-radius:20px;padding:4px 9px}.homework-reviewed-card{background:#fbfcfa}.homework-reviewed-summary{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.homework-reviewed-summary strong{color:#4d6853;font-size:13px}.notification-history-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.notification-history-head>div{display:grid;gap:4px}.notification-history-head small{color:#7b8980}.notification-delete{flex:0 0 auto}";document.head.appendChild(style);}
      const fileLink = h => h.has_private_file ? '../api/homework-file.php?id=' + encodeURIComponent(h.id) : (h.legacy_file_url || '');
      const renderPending = h => {
        const link = fileLink(h);
        return '<article class="homework-admin-card"><div class="homework-card-head"><div><span class="status">На проверке</span><h3>' + esc(h.display_name) + '</h3><div class="homework-card-meta">ID ' + esc(h.student_id) + ' · ' + esc(h.course) + ' · урок ' + esc(h.lesson_number) + '</div></div><small class="homework-card-meta">' + esc(h.submitted_at) + '</small></div><div class="homework-card-comment">' + esc(h.comment || "Без комментария") + '</div>' + (link ? '<a class="homework-card-file" href="' + esc(link) + '" target="_blank" rel="noopener">Открыть файл ↗</a>' + (h.file_name ? '<small class="homework-card-filename">' + esc(h.file_name) + '</small>' : '') : '') + '<label class="homework-card-meta">Комментарий преподавателя</label><textarea data-hw-feedback="' + esc(h.id) + '" placeholder="Напишите комментарий ученику">' + esc(h.teacher_feedback || '') + '</textarea><div class="homework-card-actions"><button data-hw-accept="' + esc(h.id) + '">✓ Принять · +10 монет</button><button data-hw-reject="' + esc(h.id) + '">Не принять</button><button class="danger" data-hw-delete="' + esc(h.id) + '">Удалить</button></div></article>';
      };
      const renderReviewed = h => { const link=fileLink(h); return '<article class="homework-admin-card homework-reviewed-card"><div class="homework-card-head"><div><span class="status">' + esc(h.status) + '</span><h3>' + esc(h.display_name) + '</h3><div class="homework-card-meta">ID ' + esc(h.student_id) + ' · ' + esc(h.course) + ' · урок ' + esc(h.lesson_number) + '</div></div><small class="homework-card-meta">' + esc(h.submitted_at) + '</small></div><div class="homework-reviewed-summary">' + (link ? '<div><a class="homework-card-file" href="' + esc(link) + '" target="_blank" rel="noopener">Открыть файл ↗</a>' + (h.file_name ? '<small class="homework-card-filename">' + esc(h.file_name) + '</small>' : '') + '</div>' : esc(h.file_name || 'Файл')) + '<strong>' + esc(h.coins_awarded || 0) + ' монет начислено</strong></div></article>'; };
      root.innerHTML = '<h3 class="homework-section-title">Новые работы <span class="homework-count">' + pending.length + '</span></h3>' + (pending.length ? pending.map(renderPending).join('') : '<div class="empty">Новых работ нет.</div>') + '<h3 class="homework-section-title">Проверенные работы <span class="homework-count">' + reviewed.length + '</span></h3>' + (reviewed.length ? reviewed.map(renderReviewed).join('') : '<div class="empty">Проверенных работ пока нет.</div>');
      root.querySelectorAll('[data-hw-accept]').forEach(b => b.addEventListener('click', async () => {
        const id=b.dataset.hwAccept;
        try { const result=await api('teacher_review_homework',{homeworkId:id,status:'Проверено',feedback:root.querySelector('[data-hw-feedback="' + id + '"]').value}); alert('Работа принята. Начислено ' + (result.coinsAwarded || 10) + ' монет.'); await loadTab(); }
        catch(e){alert(e.message);}
      }));
      root.querySelectorAll('[data-hw-reject]').forEach(b => b.addEventListener('click', async () => {
        const id=b.dataset.hwReject;
        try { await api('teacher_review_homework',{homeworkId:id,status:'Не принято',feedback:root.querySelector('[data-hw-feedback="' + id + '"]').value}); await loadTab(); }
        catch(e){alert(e.message);}
      }));
      root.querySelectorAll('[data-hw-delete]').forEach(b => b.addEventListener('click', async () => {
        const id=b.dataset.hwDelete;
        if(!confirm('Убрать эту работу из списка? Монеты не начисляются.'))return;
        try { await api('teacher_review_homework',{homeworkId:id,status:'Удалено'}); await loadTab(); }
        catch(e){alert(e.message);}
      }));
    } catch (e) { root.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; }
    return;
  }
  if (activeTab === "orders") {
    document.getElementById("section-title").textContent = "Заказы учеников";
    const root = document.getElementById("content");
    root.innerHTML = '<div class="empty">Загружаем заказы…</div>';
    try {
      const data = await api("teacher_get_orders", {course: course()});
      root.innerHTML = data.orders.length ? data.orders.map(o =>
        '<article class="item order-admin-card"><div class="order-admin-info"><h3>' + esc(o.item_title) + '</h3><p>' + esc(o.display_name) +
        ' · ID ' + esc(o.student_id) + ' · ' + esc(o.course) + '</p><small>' +
        esc(o.price) + ' монет · ' + esc(o.created_at) + ' · ' + esc(o.status) +
        '</small></div><div class="order-admin-actions"><button data-order-id="' + esc(o.id) + '" data-order-status="' + esc(o.status) + '">Изменить статус</button></div></article>'
      ).join("") : '<div class="empty">Заказов пока нет.</div>';
      root.querySelectorAll("[data-order-id]").forEach(b => b.addEventListener("click", () => teacherChangeOrder(b.dataset.orderId, b.dataset.orderStatus)));
    } catch (e) { root.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; }
    return;
  }

  await teacherAdminBaseLoadTab();

  if (activeTab === "materials") {
    const root = document.getElementById("content");
    document.getElementById("section-title").textContent = "Материалы";
    try {
      const data = await api("teacher_get_content", {course:course()});
      const rows = data.materials || [];
      const cache = Object.fromEntries(rows.map(x => [String(x.id),x]));
      root.innerHTML = '<div class="student-section-heading" style="justify-content:flex-end"><button id="material-add" class="student-add-button">＋ Добавить материал</button></div><div id="material-list">' + (rows.length ? rows.map(item => '<article class="item material-admin-row"><div><strong>'+esc(item.title)+'</strong><div class="admin-hint">'+esc(item.category||"Без фильтра")+'</div></div><div class="toolbar"><a class="material-open-button" href="'+esc(item.url)+'" target="_blank" rel="noopener">Открыть</a><button type="button" class="student-edit-icon" data-material-edit="'+esc(item.id)+'" title="Редактировать">✎</button></div></article>').join("") : '<div class="empty">Материалов пока нет.</div>') + '</div><section id="material-editor" class="admin-section hidden"></section>';
      const editor=root.querySelector("#material-editor");
      const openForm=(item={})=>{
        editor.classList.remove("hidden");
        editor.innerHTML='<h3>'+(item.id?"Изменить материал":"Добавить материал")+'</h3><form id="material-form" class="admin-form"><label>Название материала</label><input name="title" maxlength="255" required value="'+esc(item.title||"")+'"><label>Фильтр</label><input name="category" maxlength="100" value="'+esc(item.category||"")+'" placeholder="Например, Учебники, Конспекты, Журналы"><label>Ссылка на материал</label><input name="url" type="url" required value="'+esc(item.url||"")+'" placeholder="https://…"><div class="toolbar"><button type="submit">Сохранить</button><button type="button" class="danger" id="material-cancel">Отмена</button>'+(item.id?'<button type="button" class="danger" id="material-delete">Удалить</button>':"")+'</div><p id="material-form-status" class="admin-hint"></p></form>';
        editor.querySelector("#material-cancel").onclick=()=>{editor.classList.add("hidden");editor.innerHTML="";};
        editor.querySelector("#material-form").onsubmit=async event=>{event.preventDefault();const f=event.currentTarget,btn=f.querySelector('[type="submit"]'),status=f.querySelector("#material-form-status");btn.disabled=true;status.textContent="Сохраняем…";try{await api("teacher_save_material",{course:course(),id:item.id||undefined,title:f.elements.title.value.trim(),category:f.elements.category.value.trim(),url:f.elements.url.value.trim()});await loadTab();}catch(e){status.textContent=e.message;btn.disabled=false;}};
        const del=editor.querySelector("#material-delete"); if(del) del.onclick=async()=>{if(!confirm("Удалить этот материал?"))return;try{await api("teacher_save_material",{course:course(),id:item.id,operation:"delete"});await loadTab();}catch(e){alert(e.message);}};
        editor.scrollIntoView({behavior:"smooth",block:"nearest"});
      };
      root.querySelector("#material-add").onclick=()=>openForm();
      root.querySelectorAll("[data-material-edit]").forEach(btn=>btn.onclick=()=>openForm(cache[btn.dataset.materialEdit]||{}));
    } catch(e) {root.innerHTML='<p class="error">'+esc(e.message)+'</p>';}
    return;
  }
  if (activeTab === "shop") {
    const root=document.getElementById("content"); document.getElementById("section-title").textContent="Магазин";
    try {
      const data=await api("teacher_get_content",{course:course()});const rows=data.shop||[],cache=Object.fromEntries(rows.map(x=>[String(x.id),x]));
      root.innerHTML='<div class="student-section-heading shop-actions"><button id="shop-add" class="student-add-button">＋ Добавить товар</button></div><div id="shop-list">'+(rows.length?rows.map(item=>'<article class="item material-admin-row shop-admin-row">'+(item.image_url?'<img class="shop-admin-thumb" src="'+esc(item.image_url)+'" alt="">':'<div class="shop-admin-placeholder">Фото не добавлено</div>')+'<div class="shop-admin-main"><strong>'+esc(item.title)+'</strong><div class="admin-hint">'+esc(item.price)+' монет</div></div><div class="toolbar"><button type="button" class="student-edit-icon" data-shop-edit="'+esc(item.id)+'" title="Редактировать">✎</button><button type="button" class="danger" data-shop-delete="'+esc(item.id)+'">Удалить</button></div></article>').join(""):'<div class="empty">Товаров пока нет.</div>')+'</div><section id="shop-editor" class="admin-section hidden"></section>';
      const editor=root.querySelector("#shop-editor");
      const openForm=(item={})=>{
        editor.classList.remove("hidden");
        editor.innerHTML='<h3>'+(item.id?"Изменить товар":"Добавить товар")+'</h3><form id="shop-form" class="admin-form"><label>Название товара</label><input name="title" maxlength="255" required value="'+esc(item.title||"")+'"><label>Цена в монетах</label><input name="price" type="number" min="0" step="1" required value="'+esc(item.price??0)+'"><label>Фотография товара</label><input name="photo" type="file" accept="image/jpeg,image/png,image/webp"><div class="admin-hint">Загрузите фотографию в формате JPG, PNG или WEBP размером до 3 МБ.</div><img id="shop-photo-preview" class="shop-form-preview'+(item.image_url?"":" hidden")+'" src="'+esc(item.image_url||"")+'" alt="Предпросмотр товара"><div class="toolbar"><button type="submit">Сохранить</button><button type="button" class="danger" id="shop-cancel">Отмена</button>'+(item.id?'<button type="button" class="danger" id="shop-delete">Удалить товар</button>':"")+'</div><p id="shop-form-status" class="admin-hint"></p></form>';
        const form=editor.querySelector("#shop-form"),photo=form.elements.photo,preview=editor.querySelector("#shop-photo-preview");
        photo.onchange=()=>{const file=photo.files&&photo.files[0];if(!file)return;if(file.size>3*1024*1024){photo.value="";editor.querySelector("#shop-form-status").textContent="Фото больше 3 МБ.";return;}preview.src=URL.createObjectURL(file);preview.classList.remove("hidden");};
        editor.querySelector("#shop-cancel").onclick=()=>{editor.classList.add("hidden");editor.innerHTML="";};
        form.onsubmit=async event=>{event.preventDefault();const btn=form.querySelector('[type="submit"]'),status=editor.querySelector("#shop-form-status");btn.disabled=true;status.textContent="Сохраняем…";try{let imageData="";const file=photo.files&&photo.files[0];if(file){imageData=await new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(String(reader.result||""));reader.onerror=()=>reject(new Error("Не удалось прочитать фотографию."));reader.readAsDataURL(file);});}await api("teacher_save_shop_item",{course:course(),id:item.id||undefined,title:form.elements.title.value.trim(),price:Number(form.elements.price.value),imageData,imageUrl:item.image_url||"",isActive:true});await loadTab();}catch(e){status.textContent=e.message;btn.disabled=false;}};
        const del=editor.querySelector("#shop-delete");if(del)del.onclick=async()=>{if(!confirm("Удалить этот товар из магазина?"))return;try{await api("teacher_save_shop_item",{course:course(),id:item.id,operation:"delete"});await loadTab();}catch(e){alert(e.message);}};
        editor.scrollIntoView({behavior:"smooth",block:"nearest"});
      };
      root.querySelector("#shop-add").onclick=()=>openForm();
      root.querySelectorAll("[data-shop-edit]").forEach(btn=>btn.onclick=()=>openForm(cache[btn.dataset.shopEdit]||{}));
      root.querySelectorAll("[data-shop-delete]").forEach(btn=>btn.onclick=async()=>{if(!confirm("Удалить этот товар из магазина?"))return;try{await api("teacher_save_shop_item",{course:course(),id:btn.dataset.shopDelete,operation:"delete"});await loadTab();}catch(e){alert(e.message);}});
    }catch(e){root.innerHTML='<p class="error">'+esc(e.message)+'</p>';}
    return;
  }

  if (activeTab === "notifications") {
    const root=document.getElementById("content");
    if(!document.getElementById("notification-styles")){const style=document.createElement("style");style.id="notification-styles";style.textContent=".notification-composer,.notification-history{margin:0 0 18px;padding:18px 20px;border:1px solid #e6ebe6;border-radius:16px;background:#fff}.notification-composer h3,.notification-history h3{margin:0 0 8px;color:#344b43}.notification-composer .admin-form{display:grid;gap:9px}.notification-composer textarea{min-height:110px}.notification-sound-option{display:flex;align-items:center;gap:8px;font-weight:500}.notification-sound-option input{width:auto}.notification-history-item{margin:10px 0}.notification-history-item p{white-space:pre-wrap}.notification-history-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.notification-history-head>div{display:grid;gap:4px}.notification-history-head small{color:#7b8980}.notification-delete{flex:0 0 auto}.notification-composer [hidden]{display:none!important}";document.head.appendChild(style);}
    document.getElementById("section-title").textContent="Уведомления";
    root.innerHTML='<section class="notification-composer"><form id="teacher-notification-form" class="admin-form"><label>Кому отправить</label><select name="target"><option value="all">Всем ученикам</option><option value="course">Всем ученикам выбранного предмета</option><option value="student">Одному ученику</option></select><div id="notification-student-wrap" hidden><label for="notification-student">Выберите ученика</label><select name="studentId" id="notification-student"><option value="">Загрузка списка…</option></select></div><label>Заголовок</label><input name="title" maxlength="255" required placeholder="Например, Напоминание об оплате"><label>Текст уведомления</label><textarea name="body" rows="4" maxlength="10000" required placeholder="Напишите сообщение для ученика или учеников"></textarea><label class="notification-sound-option"><input type="checkbox" name="sound" checked> Включить звуковое уведомление</label><div class="toolbar"><button type="submit">Отправить уведомление</button></div><p id="notification-form-status" class="admin-hint"></p></form></section><section class="notification-history"><h3>Отправленные уведомления</h3><div id="teacher-notification-history" class="empty">Загружаем…</div></section>';
    const form=root.querySelector("#teacher-notification-form"),target=form.elements.target,studentWrap=root.querySelector("#notification-student-wrap"),studentSelect=form.elements.studentId,status=root.querySelector("#notification-form-status");
    const loadStudents=async()=>{studentSelect.innerHTML='<option value="">Загружаем список…</option>';try{const d=await api("teacher_get_students",{course:course()});studentSelect.innerHTML=(d.students||[]).map(s=>'<option value="'+esc(s.id)+'">'+esc(s.display_name)+' · ID '+esc(s.legacy_id)+'</option>').join("")||'<option value="">Нет учеников по выбранному предмету</option>';}catch(e){studentSelect.innerHTML='<option value="">Не удалось загрузить список</option>';status.textContent=e.message;}};
    target.onchange=async()=>{studentWrap.hidden=target.value!=="student";if(target.value==="student")await loadStudents();};
    const history=root.querySelector("#teacher-notification-history");
    const loadHistory=async()=>{try{const d=await api("teacher_get_notifications");history.innerHTML=(d.notifications||[]).length?d.notifications.map(n=>'<article class="item notification-history-item"><div class="notification-history-head"><div><strong>'+esc(n.title)+'</strong><small>'+esc(n.created_at)+'</small></div><button type="button" class="danger notification-delete" data-notification-delete="'+esc(n.id)+'">Удалить</button></div><p>'+esc(n.body)+'</p><small>'+esc(n.target_label)+' · Получателей: '+esc(n.recipient_count)+'</small></article>').join(""):'<div class="empty">Вы ещё не отправляли уведомления.</div>';
      history.querySelectorAll("[data-notification-delete]").forEach(button=>button.onclick=async()=>{if(!confirm("Удалить это уведомление у всех получателей?"))return;button.disabled=true;try{await api("teacher_delete_notification",{notificationId:button.dataset.notificationDelete});await loadHistory();}catch(e){button.disabled=false;alert(e.message);}});}catch(e){history.innerHTML='<p class="error">'+esc(e.message)+'</p>';}};
    form.onsubmit=async e=>{e.preventDefault();const title=form.elements.title.value.trim(),body=form.elements.body.value.trim();if(!title||!body){status.textContent="Заполните заголовок и текст уведомления.";return;}if(target.value==="student"&&!studentSelect.value){status.textContent="Выберите ученика.";return;}const button=form.querySelector('[type="submit"]');button.disabled=true;status.textContent="Отправляем…";try{const d=await api("teacher_send_notification",{target:target.value,studentId:studentSelect.value||"",course:course(),title,body,sound:form.elements.sound.checked});status.textContent="Уведомление отправлено. Получателей: "+d.recipientCount+".";form.elements.title.value="";form.elements.body.value="";await loadHistory();}catch(err){status.textContent=err.message;}finally{button.disabled=false;}};
    await loadHistory();
    return;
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

window.teacherBadgeHtml = function(key, title, number = "") {
  const files = { first_lesson:"first-lesson.svg", trial_lesson:"trial-lesson.svg", level_up:"level-up.svg" };
  const file = files[key] || "milestone.svg";
  return '<span class="student-medal" title="' + esc(title) + '"><img src="badges/' + file + '" alt="' + esc(title) + '">' +
    (number ? '<b>' + esc(number) + '</b>' : '') + '</span>';
};
window.teacherBuildBadgeStrip = function(count, badges = []) {
  let html = Number(count) >= 1 ? teacherBadgeHtml("first_lesson", "Первый урок") : "";
  for (let n=10; n<=Number(count); n+=10) html += teacherBadgeHtml("lessons_"+n, n+" уроков", n);
  (badges || []).forEach(b => html += teacherBadgeHtml(b.badge_key || b.key, b.title || "Достижение"));
  return html || '<span class="admin-hint">Пока нет медалей</span>';
};

function openScheduleInlineEditor(button, fields, save) {
 const row=button.closest(".schedule-overview-row,.schedule-slot-chip");if(!row)return;
 const parent=row.parentElement,previous=parent.querySelector(":scope > .schedule-inline-editor");if(previous)previous.remove();
 const form=document.createElement("form");form.className="schedule-form schedule-inline-editor";
 form.innerHTML=fields.map(f=>'<label>'+esc(f.label)+'</label><input name="'+esc(f.name)+'" type="'+esc(f.type||"text")+'" value="'+esc(f.value??"")+'"'+(f.step?' step="'+esc(f.step)+'"':'')+(f.min!==undefined?' min="'+esc(f.min)+'"':'')+(f.max!==undefined?' max="'+esc(f.max)+'"':'')+' required>').join("")+'<div class="schedule-inline-actions"><button type="submit">Сохранить</button><button type="button" class="schedule-inline-cancel">Отмена</button></div>';
 form.onsubmit=async e=>{e.preventDefault();const values=Object.fromEntries(fields.map(f=>[f.name,form.elements[f.name].value]));const submit=form.querySelector('[type="submit"]');submit.disabled=true;try{await save(values);await loadTab();}catch(err){alert(err.message);submit.disabled=false;}};
 form.querySelector(".schedule-inline-cancel").onclick=()=>form.remove();row.insertAdjacentElement("afterend",form);form.scrollIntoView({behavior:"smooth",block:"nearest"});form.querySelector("input")?.focus();
}

window.teacherRenderScheduleCalendar = async function(root) {
  const renderId = (window.teacherScheduleRenderId || 0) + 1;
  window.teacherScheduleRenderId = renderId;
  const data = await api("teacher_get_schedule", {course:course()});
  // Не позволяем более старому запросу перерисовать календарь поверх свежего.
  if (renderId !== window.teacherScheduleRenderId || activeTab !== "schedule" || root !== document.getElementById("content")) return;
  const individual = data.individual || [], groups = data.groups || [];
  const pad=n=>String(n).padStart(2,"0");
  const keyOf=(raw,fallback)=>{
    const value=String(raw||"").trim();
    let m=value.match(/^(\d{4})-(\d{2})-(\d{2})$/); if(m)return value;
    m=value.match(/^(\d{1,2})[.-](\d{1,2})[.-](\d{4})$/); if(m)return m[3]+"-"+pad(m[2])+"-"+pad(m[1]);
    const dt=fallback?new Date(String(fallback).replace(" ","T")+"Z"):new Date(value);
    if(Number.isNaN(dt.getTime()))return "";
    const parts=new Intl.DateTimeFormat("en-CA",{timeZone:"Europe/Moscow",year:"numeric",month:"2-digit",day:"2-digit"}).formatToParts(dt);
    const get=t=>parts.find(p=>p.type===t)?.value||"";
    return get("year")+"-"+get("month")+"-"+get("day");
  };
  const toKey=d=>d.getFullYear()+"-"+pad(d.getMonth()+1)+"-"+pad(d.getDate());
  const todayParts=new Intl.DateTimeFormat("en-CA",{timeZone:"Europe/Moscow",year:"numeric",month:"2-digit",day:"2-digit"}).formatToParts(new Date());
  const part=t=>todayParts.find(p=>p.type===t)?.value||"01";
  const today=new Date(Number(part("year")),Number(part("month"))-1,Number(part("day")));
  let selectedDate=window.teacherScheduleSelectedDate||toKey(today);if(!/^\d{4}-\d{2}-\d{2}$/.test(selectedDate))selectedDate=toKey(today);let month=window.teacherScheduleMonth?new Date(window.teacherScheduleMonth+"-01T00:00:00"):new Date(Number(selectedDate.slice(0,4)),Number(selectedDate.slice(5,7))-1,1);
  const titleDate=key=>{const [y,m,d]=key.split("-").map(Number);return new Date(y,m-1,d).toLocaleDateString("ru-RU",{weekday:"long",day:"numeric",month:"long",year:"numeric"});};
  const daySlots=key=>individual.filter(s=>keyOf(s.legacy_date_text,s.starts_at)===key);
  const dayGroups=key=>groups.filter(s=>keyOf(s.legacy_date_text,s.starts_at)===key);
  const dateLabel=key=>{const [y,m,d]=key.split("-");return d+"."+m+"."+y;};
  const sortedItems=[
    ...individual.map(s=>({kind:"individual",key:keyOf(s.legacy_date_text,s.starts_at),time:s.legacy_time_text||"",data:s})),
    ...groups.map(s=>({kind:"group",key:keyOf(s.legacy_date_text,s.starts_at),time:s.legacy_time_text||"",data:s}))
  ].filter(x=>x.key).sort((a,b)=>(a.key+" "+a.time).localeCompare(b.key+" "+b.time));
  if(!document.getElementById("schedule-calendar-styles")){
    const css=document.createElement("style");css.id="schedule-calendar-styles";
    css.textContent=".notification-composer,.notification-history{margin:0 0 18px;padding:18px 20px;border:1px solid #e6ebe6;border-radius:16px;background:#fff}.notification-composer h3,.notification-history h3{margin:0 0 8px;color:#344b43}.notification-composer .admin-form{display:grid;gap:9px}.notification-composer textarea{min-height:110px}.notification-sound-option{display:flex;align-items:center;gap:8px;font-weight:500}.notification-sound-option input{width:auto}.notification-history-item{margin:10px 0}.notification-history-item p{white-space:pre-wrap}.notification-composer [hidden]{display:none!important}.schedule-calendar{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(290px,.9fr);gap:20px;margin:0 0 18px;padding:20px;border:1px solid #e6e9e6;border-radius:20px;background:#fff;box-shadow:0 8px 26px rgba(49,67,57,.055)}.schedule-calendar h3{margin:0 0 12px;color:#344b43}.schedule-month{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}.schedule-month strong{text-transform:capitalize;font-size:18px;color:#344b43}.schedule-month button{width:38px;height:38px;padding:0;background:#f1f4f0;color:#52675b;border:1px solid #e1e8e0;font-size:22px}.schedule-week,.schedule-days{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:6px}.schedule-week span{text-align:center;color:#839087;font-size:12px;padding:6px 0}button.schedule-day{position:relative;min-height:54px;border-radius:10px;padding:7px 4px;background:#fff!important;color:#66736a!important;border:1px solid transparent!important;box-shadow:none!important;font-weight:550;transition:background .15s,border-color .15s}.schedule-calendar button.schedule-day:hover{background:#f7f8f5!important;border-color:#e8ece6!important;color:#405347!important;box-shadow:none!important}.schedule-calendar button.schedule-day.selected{background:#f0f3ed!important;border-color:#dce4d9!important;color:#344b3d!important;box-shadow:none!important;font-weight:750}.schedule-day.outside{opacity:.28}.schedule-day.has-free:after,.schedule-day.has-booked:after{content:'';position:absolute;bottom:5px;width:6px;height:6px;border-radius:50%;left:calc(50% - 3px)}.schedule-day.has-free:after{background:#8aa98f}.schedule-day.has-booked:after{background:#6688a0}.schedule-day.has-free.has-booked:after{background:linear-gradient(90deg,#8aa98f 50%,#6688a0 50%);width:10px;left:calc(50% - 5px)}.schedule-day.has-group:before{content:'';position:absolute;top:5px;right:5px;width:5px;height:5px;border-radius:50%;background:#b6a4c7}.schedule-day.has-group{box-shadow:none}.schedule-side{border-left:1px solid #edf0ec;padding-left:20px}.schedule-slots-list{display:grid;gap:8px;margin:10px 0 16px}.schedule-slot-chip{display:grid;grid-template-columns:58px minmax(0,1fr) auto;align-items:center;gap:10px;padding:10px 12px;border:1px solid #e6ebe6;border-radius:12px;background:#fafbf9;color:#40554a;font-size:13px}.schedule-slot-chip strong{color:#344b43;font-size:14px}.schedule-slot-chip .slot-state{font-size:12px;font-weight:700;padding:5px 9px;border-radius:20px;white-space:nowrap}.schedule-slot-actions{display:inline-flex;align-items:center;gap:5px;justify-self:end}.schedule-edit-slot{width:26px;height:26px;padding:0;border:1px solid #dce7df;border-radius:8px;background:#f6faf6;color:#557966;font-size:16px;line-height:1;cursor:pointer}.schedule-delete-slot{width:26px;height:26px;padding:0;border:1px solid #eadcdb;border-radius:8px;background:#fff7f6;color:#a45c57;font-size:18px;line-height:1;cursor:pointer}.schedule-slot-chip.is-free{border-left:3px solid #9bb99e}.schedule-slot-chip.is-free .slot-state{background:#edf5ee;color:#4f7956}.schedule-slot-chip.is-booked{border-left:3px solid #8daabd}.schedule-slot-chip.is-booked .slot-state{background:#edf3f7;color:#496d84}.schedule-slot-chip.is-group{border-left:3px solid #c6b5d8}.schedule-slot-chip.is-group .slot-state{background:#f3eef7;color:#78628b}.schedule-form{display:grid;gap:9px}.schedule-time-row{display:flex;gap:8px;align-items:center}.schedule-time-row input{flex:1}.schedule-time-row button{background:#f5eeee;color:#96616a;padding:8px 11px}.schedule-form button[type=submit],.schedule-group-toggle{background:#557966;color:#fff}.schedule-group-wrap{border-top:1px solid #edf0ec;margin-top:18px;padding-top:16px}.schedule-group-toggle{width:100%;display:flex;justify-content:space-between;align-items:center;text-align:left;background:#edf3ee;color:#42634e;border:1px solid #dce8de}.schedule-group-form{margin-top:12px;padding:14px;border:1px solid #e4ebe4;border-radius:14px;background:#fafcf9}.schedule-group-form label{font-size:13px;font-weight:700;color:#607568}.schedule-calendar .admin-hint{color:#7b8980}.schedule-group-form[hidden],.schedule-individual-form[hidden]{display:none!important}.schedule-add-toggle{width:100%;display:flex;align-items:center;justify-content:space-between;gap:12px;text-align:left;background:#fff;color:#4c6655;border:1px solid #e4ebe4;border-radius:12px;padding:13px 15px;font-weight:650}.schedule-add-toggle:hover{background:#f7f9f6}.schedule-add-toggle .schedule-add-action{flex:0 0 auto;padding:7px 12px;border-radius:9px;background:#edf3ed;color:#47654e;font-size:13px;font-weight:750}.schedule-add-toggle .schedule-add-action::first-letter{font-size:16px}.schedule-add-wrap{margin-top:18px;padding-top:16px;border-top:1px solid #edf0ec}.schedule-individual-form{margin-top:12px;padding:14px;border:1px solid #e4ebe4;border-radius:14px;background:#fafcf9}.schedule-weekend-note{margin-top:10px}@media(max-width:760px){.schedule-calendar{grid-template-columns:1fr;padding:15px}.schedule-side{border-left:0;border-top:1px solid #edf0ec;padding:16px 0 0}.schedule-day{min-height:44px}.schedule-slot-chip{grid-template-columns:48px minmax(0,1fr);}.schedule-slot-chip .slot-state{grid-column:2;justify-self:start}}.schedule-overview{margin-top:18px;padding:18px 20px;border:1px solid #e6e9e6;border-radius:18px;background:#fff}.schedule-overview h3{margin:0 0 5px;color:#344b43}.schedule-overview .schedule-period{margin:0 0 14px;color:#7b8980;font-size:13px}.schedule-overview-row{display:grid;grid-template-columns:100px 65px minmax(0,1fr) auto auto;gap:12px;align-items:center;padding:11px 12px;border-bottom:1px solid #eef1ed}.schedule-overview-actions{display:inline-flex;align-items:center;justify-content:flex-end;gap:5px;white-space:nowrap}.schedule-complete-slot{width:26px;height:26px;padding:0;border:1px solid #d6e8d8;border-radius:8px;background:#f0f8f0;color:#3e8050;font-size:17px;line-height:1;cursor:pointer}.schedule-overview-actions button:disabled{opacity:.5;cursor:wait}.schedule-missed-slot{width:26px;height:26px;padding:0;border:1px solid #f0dfc8;border-radius:8px;background:#fff8ed;color:#9a6700;font-size:17px;line-height:1;cursor:pointer}.schedule-inline-editor{grid-column:1/-1;margin:8px 0 12px;padding:14px;border:1px solid #dfe9df;border-radius:13px;background:#f8fbf7}.schedule-inline-editor label{font-size:13px;font-weight:700;color:#607568}.schedule-inline-editor input{width:100%;min-width:0}.schedule-inline-actions{display:flex;gap:8px;flex-wrap:wrap}.schedule-inline-actions button{min-height:42px}.schedule-inline-actions .schedule-inline-cancel{background:#edf1ed;color:#53675a}@media(max-width:650px){.schedule-overview{padding:12px}.schedule-overview-row{grid-template-columns:minmax(0,1fr) auto;gap:6px 10px;padding:12px 4px}.schedule-overview-date{grid-column:1}.schedule-overview-time{grid-column:2;grid-row:1;text-align:right}.schedule-overview-student{grid-column:1/-1;min-width:0;overflow-wrap:anywhere}.schedule-overview-state{grid-column:1!important;grid-row:auto!important}.schedule-overview-actions{grid-column:2!important;grid-row:3!important;justify-self:end;flex-wrap:nowrap}.schedule-inline-editor{grid-column:1/-1}.schedule-inline-actions button{flex:1}.schedule-slot-chip{grid-template-columns:52px minmax(0,1fr)}.schedule-slot-actions{grid-column:1/-1;justify-self:end}.schedule-slot-chip .slot-state{grid-column:2;justify-self:start}}.schedule-overview-row:last-child{border-bottom:0}.schedule-overview-row .schedule-overview-date{color:#607568;font-weight:650}.schedule-overview-row .schedule-overview-time{font-weight:750;color:#344b43}.schedule-overview-row .schedule-overview-student{color:#52665a}.schedule-overview-row .schedule-overview-state{font-size:12px;font-weight:700;padding:5px 10px;border-radius:20px;background:#edf5ee;color:#4f7956}.schedule-overview-row.is-booked .schedule-overview-state{background:#edf3f7;color:#496d84}.schedule-overview-row.is-group .schedule-overview-state{background:#f3eef7;color:#78628b}@media(max-width:650px){.schedule-overview{padding:14px}.schedule-overview-row{grid-template-columns:76px 52px minmax(0,1fr) auto;gap:7px;font-size:12px}.schedule-overview-row .schedule-overview-state{grid-column:3;justify-self:start}.schedule-overview-actions{grid-column:4;grid-row:1 / span 2;flex-wrap:wrap}}";
    document.head.appendChild(css);
  }
  const shell=document.createElement("section");shell.className="schedule-calendar";
  const week=["Пн","Вт","Ср","Чт","Пт","Сб","Вс"];
  const render=()=>{
    const first=new Date(month.getFullYear(),month.getMonth(),1), offset=(first.getDay()+6)%7;
    let cells="";
    for(let i=0;i<42;i++){
      const date=new Date(month.getFullYear(),month.getMonth(),i-offset+1),key=toKey(date),outside=date.getMonth()!==month.getMonth();
      const slots=daySlots(key),hasFree=slots.some(s=>s.status==="available"),hasBooked=slots.some(s=>s.status==="booked"),hasGroup=dayGroups(key).length>0;
      cells+='<button type="button" class="schedule-day'+(outside?' outside':'')+(key===selectedDate?' selected':'')+(hasFree?' has-free':'')+(hasBooked?' has-booked':'')+(hasGroup?' has-group':'')+'" data-calendar-date="'+key+'">'+date.getDate()+'</button>';
    }
    const slots=daySlots(selectedDate),dayGroup=dayGroups(selectedDate);
    const slotHtml=slots.map(s=>{
      const booked=s.status==="booked",free=s.status==="available";
      const name=s.display_name?esc(s.display_name)+(s.student_id?" · ID "+esc(s.student_id):""):"";
      const state=booked?"Занято":free?"Свободно":s.status==="completed"?"Состоялось":"Отменено";
      const dateText=String(s.legacy_date_text||"");const dateMatch=dateText.match(/^(\d{1,2})[.](\d{1,2})[.](\d{4})$/);const dateValue=/^\d{4}-\d{2}-\d{2}$/.test(dateText)?dateText:dateMatch?dateMatch[3]+"-"+dateMatch[2].padStart(2,"0")+"-"+dateMatch[1].padStart(2,"0"):String(s.starts_at||"").slice(0,10);const isManual=s.source==="manual";const canEditBooking=isManual||(booked&&s.booking_id);return '<div class="schedule-slot-chip '+(booked?'is-booked':free?'is-free':'is-other')+'"><strong>'+esc(s.legacy_time_text||"—")+'</strong><span>'+(booked?(name||"Записан ученик"):free?"Индивидуальное занятие":"") +'</span><span class="slot-state">'+state+'</span><span class="schedule-slot-actions">'+(free?'<button type="button" class="schedule-edit-slot" data-edit-individual="'+esc(s.id)+'" data-date="'+esc(dateValue)+'" data-time="'+esc(s.legacy_time_text||"10:00")+'" aria-label="Редактировать слот" title="Редактировать">✎</button>':canEditBooking?'<button type="button" class="schedule-edit-slot" data-edit-booking="'+esc(s.booking_id)+'" data-student="'+esc(s.student_profile_id||"")+'" data-date="'+esc(dateValue)+'" data-time="'+esc(s.legacy_time_text||"10:00")+'" aria-label="Редактировать запись" title="Редактировать">✎</button>':'')+(isManual?'<button type="button" class="schedule-delete-slot" data-delete-manual="'+esc(s.id)+'" data-student="'+esc(s.student_profile_id||"")+'" aria-label="Удалить запись" title="Удалить запись">×</button>':'<button type="button" class="schedule-delete-slot" data-delete-individual="'+esc(s.id)+'" aria-label="Удалить слот" title="Удалить слот">×</button>')+'</span></div>';
    }).join("");
    const groupHtml=dayGroup.map(g=>{const count=Number(g.bookings||g.legacy_booked_count||0);const dateText=String(g.legacy_date_text||"");const dateMatch=dateText.match(/^(\d{1,2})[.](\d{1,2})[.](\d{4})$/);const dateValue=/^\d{4}-\d{2}-\d{2}$/.test(dateText)?dateText:dateMatch?dateMatch[3]+"-"+dateMatch[2].padStart(2,"0")+"-"+dateMatch[1].padStart(2,"0"):String(g.starts_at||"").slice(0,10);return '<div class="schedule-slot-chip is-group"><strong>'+esc(g.legacy_time_text||"—")+'</strong><span>'+esc(g.title||"Групповое занятие")+(g.booked_students?' · '+esc(g.booked_students):'')+'</span><span class="slot-state">'+count+' / '+esc(g.capacity)+' мест</span><span class="schedule-slot-actions"><button type="button" class="schedule-edit-slot" data-edit-group="'+esc(g.id)+'" data-date="'+esc(dateValue)+'" data-time="'+esc(g.legacy_time_text||"10:00")+'" data-title="'+esc(g.title||"Групповое занятие")+'" data-capacity="'+esc(g.capacity||4)+'" aria-label="Редактировать занятие" title="Редактировать">✎</button><button type="button" class="schedule-delete-slot" data-delete-group="'+esc(g.id)+'" aria-label="Удалить групповое занятие" title="Удалить занятие">×</button></span></div>';}).join("");
    shell.innerHTML='<div><div class="schedule-month"><button type="button" id="schedule-prev" aria-label="Предыдущий месяц">‹</button><strong>'+month.toLocaleDateString("ru-RU",{month:"long",year:"numeric"})+'</strong><button type="button" id="schedule-next" aria-label="Следующий месяц">›</button></div><div class="schedule-week">'+week.map(x=>'<span>'+x+'</span>').join("")+'</div><div class="schedule-days">'+cells+'</div><p class="admin-hint schedule-weekend-note">Зелёная отметка — свободные слоты, синяя — занятые, лиловая линия — групповые занятия.</p></div>'+
      '<div class="schedule-side"><h3>'+titleDate(selectedDate)+'</h3><div class="schedule-slots-list">'+(slotHtml+groupHtml||'<p class="admin-hint">На этот день пока нет слотов.</p>')+'</div>'+
      '<div class="schedule-add-wrap manual-booking-wrap"><button type="button" class="schedule-add-toggle" id="manual-booking-toggle" aria-expanded="false"><span>Записать ученика вручную</span><span class="schedule-add-action">＋ Записать</span></button><form id="manual-booking-form" class="schedule-form schedule-individual-form" hidden style="display:none"><label>Ученик</label><select name="studentId" required><option value="">Выберите ученика</option></select><label>Дата</label><input type="date" name="date" value="'+selectedDate+'" required><label>Время</label><input type="time" name="time" step="900" value="10:00" required><button type="submit">Подтвердить запись</button></form></div>'+
      '<div class="schedule-add-wrap"><button type="button" class="schedule-add-toggle" id="calendar-individual-toggle" aria-expanded="false"><span>Добавить индивидуальные слоты</span><span class="schedule-add-action">＋ Добавить</span></button><form id="calendar-slot-form" class="schedule-form schedule-individual-form" hidden style="display:none"><label>Дата</label><input type="date" name="date" value="'+selectedDate+'" required><div id="calendar-times"></div><button type="button" id="calendar-add-time">＋ Добавить время</button><button type="submit">Сохранить слоты</button></form></div>'+
      '<div class="schedule-group-wrap"><button type="button" class="schedule-add-toggle" id="calendar-group-toggle" aria-expanded="false"><span>Групповое занятие</span><span class="schedule-add-action">＋ Добавить</span></button><form id="calendar-group-form" class="schedule-form schedule-group-form" hidden style="display:none"><label>Дата</label><input type="date" name="date" value="'+selectedDate+'" required><label>Время</label><input type="time" name="time" step="900" value="10:00" required><label>Название занятия</label><input type="text" name="title" maxlength="255" placeholder="Например, разговорный клуб" required><label>Количество мест</label><input type="number" name="capacity" min="1" max="100" step="1" value="4" required><button type="submit">Сохранить групповое занятие</button></form></div></div>';
    shell.querySelectorAll("[data-edit-individual]").forEach(b=>b.addEventListener("click",()=>openScheduleInlineEditor(b,[{name:"date",label:"Дата",type:"date",value:b.dataset.date},{name:"time",label:"Время",type:"time",value:b.dataset.time,step:"900"}],v=>api("teacher_save_individual_slot",{course:course(),id:b.dataset.editIndividual,...v}))));
    shell.querySelectorAll("[data-edit-booking]").forEach(b=>b.addEventListener("click",()=>openScheduleInlineEditor(b,[{name:"date",label:"Дата",type:"date",value:b.dataset.date},{name:"time",label:"Время",type:"time",value:b.dataset.time,step:"900"}],v=>api("teacher_admin_update_booking",{bookingId:b.dataset.editBooking,studentId:b.dataset.student,status:"booked",...v}))));
    shell.querySelectorAll("[data-delete-manual]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Удалить запись ученика? Она исчезнет из истории записей. Это действие нельзя отменить."))return;try{await api("teacher_admin_delete_booking",{bookingId:b.dataset.deleteManual,studentId:b.dataset.student});await loadTab();}catch(e){alert(e.message);}}));
    shell.querySelectorAll("[data-edit-group]").forEach(b=>b.addEventListener("click",()=>openScheduleInlineEditor(b,[{name:"date",label:"Дата",type:"date",value:b.dataset.date},{name:"time",label:"Время",type:"time",value:b.dataset.time,step:"900"},{name:"title",label:"Название занятия",type:"text",value:b.dataset.title},{name:"capacity",label:"Количество мест",type:"number",value:b.dataset.capacity,min:1,max:100}],v=>api("teacher_save_group_slot",{course:course(),id:b.dataset.editGroup,...v,capacity:Number(v.capacity)}))));
    shell.querySelectorAll("[data-delete-individual]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Удалить слот? Если к нему привязана запись ученика, она тоже будет удалена из истории. Это действие нельзя отменить."))return;b.disabled=true;try{await api("teacher_save_individual_slot",{course:course(),id:b.dataset.deleteIndividual,operation:"delete"});await loadTab();}catch(e){b.disabled=false;alert(e.message);}}));
    shell.querySelectorAll("[data-delete-group]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Удалить групповое занятие и все записи учеников на него? Это действие нельзя отменить."))return;b.disabled=true;try{await api("teacher_save_group_slot",{course:course(),id:b.dataset.deleteGroup,operation:"delete"});await loadTab();}catch(e){b.disabled=false;alert(e.message);}}));
    shell.querySelectorAll("[data-calendar-date]").forEach(b=>b.addEventListener("click",()=>{selectedDate=b.dataset.calendarDate;window.teacherScheduleSelectedDate=selectedDate;window.teacherScheduleMonth=selectedDate.slice(0,7);const chosen=new Date(selectedDate+"T00:00:00");if(chosen.getMonth()!==month.getMonth()||chosen.getFullYear()!==month.getFullYear())month=new Date(chosen.getFullYear(),chosen.getMonth(),1);render();}));
    shell.querySelector("#schedule-prev").onclick=()=>{month=new Date(month.getFullYear(),month.getMonth()-1,1);selectedDate=toKey(month);window.teacherScheduleSelectedDate=selectedDate;window.teacherScheduleMonth=selectedDate.slice(0,7);render();};
    shell.querySelector("#schedule-next").onclick=()=>{month=new Date(month.getFullYear(),month.getMonth()+1,1);selectedDate=toKey(month);window.teacherScheduleSelectedDate=selectedDate;window.teacherScheduleMonth=selectedDate.slice(0,7);render();};
    const individualToggle=shell.querySelector("#calendar-individual-toggle"),individualForm=shell.querySelector("#calendar-slot-form");
    individualToggle.onclick=()=>{individualForm.hidden=!individualForm.hidden;individualForm.style.display=individualForm.hidden?"none":"grid";individualToggle.setAttribute("aria-expanded",String(!individualForm.hidden));individualToggle.querySelector(".schedule-add-action").textContent=individualForm.hidden?"＋ Добавить":"− Свернуть";};
    const rows=shell.querySelector("#calendar-times");
    const addTime=(value="10:00")=>{const row=document.createElement("div");row.className="schedule-time-row";row.innerHTML='<input type="time" step="900" value="'+value+'" required><button type="button" aria-label="Убрать время">Убрать</button>';row.querySelector("button").onclick=()=>row.remove();rows.appendChild(row);};
    addTime("10:00");addTime("11:00");shell.querySelector("#calendar-add-time").onclick=()=>addTime();
    shell.querySelector("#calendar-slot-form").onsubmit=async e=>{e.preventDefault();const date=shell.querySelector('#calendar-slot-form [name="date"]').value;const times=[...rows.querySelectorAll('input[type="time"]')].map(x=>x.value).filter(Boolean);if(!date){alert("Укажите дату.");return;}if(!times.length){alert("Добавьте хотя бы одно время.");return;}try{const result=await api("teacher_save_individual_slots",{course:course(),date,times});alert("Создано слотов: "+result.created.length+". Уже существовало: "+result.skipped.length+".");await loadTab();}catch(err){alert(err.message);}};
    const manualToggle=shell.querySelector("#manual-booking-toggle"),manualForm=shell.querySelector("#manual-booking-form");
    manualToggle.onclick=async()=>{manualForm.hidden=!manualForm.hidden;manualForm.style.display=manualForm.hidden?"none":"grid";manualToggle.setAttribute("aria-expanded",String(!manualForm.hidden));manualToggle.querySelector(".schedule-add-action").textContent=manualForm.hidden?"＋ Записать":"− Свернуть";if(!manualForm.hidden){manualForm.elements.date.value=selectedDate;const select=manualForm.elements.studentId;select.innerHTML='<option value="">Загружаем учеников…</option>';try{const students=await api("teacher_get_students",{course:course()});select.innerHTML='<option value="">Выберите ученика</option>'+(students.students||[]).map(s=>'<option value="'+esc(s.id)+'">'+esc(s.display_name)+' · ID '+esc(s.legacy_id)+'</option>').join("");if(!students.students?.length)select.innerHTML='<option value="">Нет учеников по выбранному предмету</option>';}catch(err){select.innerHTML='<option value="">Не удалось загрузить список</option>';alert(err.message);}}};
    manualForm.onsubmit=async e=>{e.preventDefault();const f=e.currentTarget,button=f.querySelector('[type="submit"]');button.disabled=true;try{await api("teacher_create_manual_booking",{course:course(),studentId:f.elements.studentId.value,date:f.elements.date.value,time:f.elements.time.value});alert("Ученик записан на занятие.");await loadTab();}catch(err){alert(err.message);button.disabled=false;}};
    const groupToggle=shell.querySelector("#calendar-group-toggle"),groupForm=shell.querySelector("#calendar-group-form");
    groupToggle.onclick=()=>{groupForm.hidden=!groupForm.hidden;groupForm.style.display=groupForm.hidden?"none":"grid";groupToggle.setAttribute("aria-expanded",String(!groupForm.hidden));groupToggle.querySelector(".schedule-add-action").textContent=groupForm.hidden?"＋ Добавить":"− Свернуть";if(!groupForm.hidden)groupForm.elements.date.value=selectedDate;};
    groupForm.onsubmit=async e=>{e.preventDefault();const f=e.currentTarget;try{await api("teacher_save_group_slot",{course:course(),date:f.elements.date.value,time:f.elements.time.value,title:f.elements.title.value.trim(),capacity:Number(f.elements.capacity.value)});await loadTab();}catch(err){alert(err.message);}};
  };
  render();root.innerHTML="";root.appendChild(shell);
  const overview=document.createElement("section");overview.className="schedule-overview";
  const periodKeys=sortedItems.map(x=>x.key).sort();
  const period=periodKeys.length?dateLabel(periodKeys[0])+" — "+dateLabel(periodKeys[periodKeys.length-1]):"Пока нет добавленных слотов";
  overview.innerHTML='<h3>Расписание</h3><p class="schedule-period">Все слоты выбранного предмета на период: '+period+'</p>'+(sortedItems.length?sortedItems.map(item=>{
    if(item.kind==="individual"){
      const s=item.data,booked=s.status==="booked",free=s.status==="available",student=s.display_name?esc(s.display_name)+(s.student_id?" · ID "+esc(s.student_id):""):"—";
      const state=booked?"Занято":free?"Свободно":s.status==="completed"?"Состоялось":"Отменено";
      const actions=booked
        ? '<button type="button" class="schedule-edit-slot" data-overview-edit-booking="'+esc(s.booking_id||"")+'" data-student="'+esc(s.student_profile_id||"")+'" data-date="'+item.key+'" data-time="'+esc(item.time||"10:00")+'" title="Изменить дату или время" aria-label="Редактировать запись">✎</button><button type="button" class="schedule-delete-slot" data-overview-delete-booking="'+esc(s.booking_id||"")+'" title="Удалить запись" aria-label="Удалить запись">×</button><button type="button" class="schedule-complete-slot" data-overview-complete-booking="'+esc(s.booking_id||"")+'" title="Отметить как состоявшееся" aria-label="Занятие состоялось">✓</button><button type="button" class="schedule-missed-slot" data-overview-missed-booking="'+esc(s.booking_id||"")+'" title="Отметить, что ученик не пришёл" aria-label="Ученик не пришёл">⊘</button>'
        : free
          ? '<button type="button" class="schedule-edit-slot" data-overview-edit-individual="'+esc(s.id)+'" data-date="'+item.key+'" data-time="'+esc(item.time||"10:00")+'" title="Редактировать слот" aria-label="Редактировать слот">✎</button><button type="button" class="schedule-delete-slot" data-overview-delete-individual="'+esc(s.id)+'" title="Удалить слот" aria-label="Удалить слот">×</button>'
          : '';
      return '<div class="schedule-overview-row '+(booked?'is-booked':free?'':'is-other')+'"><span class="schedule-overview-date">'+dateLabel(item.key)+'</span><span class="schedule-overview-time">'+esc(item.time||"—")+'</span><span class="schedule-overview-student">'+(booked?student:"")+'</span><span class="schedule-overview-state">'+state+'</span><span class="schedule-overview-actions">'+actions+'</span></div>';
    }
    const g=item.data,count=Number(g.bookings||g.legacy_booked_count||0);
    const dateValue=item.key;
    return '<div class="schedule-overview-row is-group"><span class="schedule-overview-date">'+dateLabel(item.key)+'</span><span class="schedule-overview-time">'+esc(item.time||"—")+'</span><span class="schedule-overview-student">'+esc(g.title||"Групповое занятие")+(g.booked_students?' · '+esc(g.booked_students):'')+'</span><span class="schedule-overview-state">'+count+' / '+esc(g.capacity)+' мест</span><span class="schedule-overview-actions"><button type="button" class="schedule-edit-slot" data-overview-edit-group="'+esc(g.id)+'" data-date="'+dateValue+'" data-time="'+esc(item.time||"10:00")+'" data-title="'+esc(g.title||"Групповое занятие")+'" data-capacity="'+esc(g.capacity||4)+'" title="Редактировать занятие" aria-label="Редактировать занятие">✎</button><button type="button" class="schedule-delete-slot" data-overview-delete-group="'+esc(g.id)+'" title="Удалить групповое занятие" aria-label="Удалить групповое занятие">×</button></span></div>';
  }).join(""):'<div class="empty">Слотов пока нет. Добавьте первые индивидуальные или групповые занятия.</div>');
  root.appendChild(overview);
  overview.querySelectorAll("[data-overview-edit-individual]").forEach(b=>b.addEventListener("click",()=>openScheduleInlineEditor(b,[{name:"date",label:"Дата",type:"date",value:b.dataset.date},{name:"time",label:"Время",type:"time",value:b.dataset.time,step:"900"}],v=>api("teacher_save_individual_slot",{course:course(),id:b.dataset.overviewEditIndividual,...v}))));
  overview.querySelectorAll("[data-overview-delete-individual]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Удалить свободный слот?"))return;try{await api("teacher_save_individual_slot",{course:course(),id:b.dataset.overviewDeleteIndividual,operation:"delete"});await loadTab();}catch(e){alert(e.message);}}));
  overview.querySelectorAll("[data-overview-edit-booking]").forEach(b=>b.addEventListener("click",()=>openScheduleInlineEditor(b,[{name:"date",label:"Дата",type:"date",value:b.dataset.date},{name:"time",label:"Время",type:"time",value:b.dataset.time,step:"900"}],v=>api("teacher_admin_update_booking",{bookingId:b.dataset.overviewEditBooking,studentId:b.dataset.student,status:"booked",...v}))));
  overview.querySelectorAll("[data-overview-delete-booking]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Удалить запись ученика? Слот снова станет свободным."))return;try{await api("teacher_delete_booking",{bookingId:b.dataset.overviewDeleteBooking});await loadTab();}catch(e){alert(e.message);}}));
  overview.querySelectorAll("[data-overview-complete-booking]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Отметить занятие как состоявшееся?"))return;try{await api("teacher_update_booking_status",{bookingId:b.dataset.overviewCompleteBooking,status:"completed"});await loadTab();}catch(e){alert(e.message);}}));
  overview.querySelectorAll("[data-overview-missed-booking]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Отметить, что ученик не пришёл на занятие?"))return;try{await api("teacher_update_booking_status",{bookingId:b.dataset.overviewMissedBooking,status:"missed"});await loadTab();}catch(e){alert(e.message);}}));
  overview.querySelectorAll("[data-overview-edit-group]").forEach(b=>b.addEventListener("click",()=>openScheduleInlineEditor(b,[{name:"date",label:"Дата",type:"date",value:b.dataset.date},{name:"time",label:"Время",type:"time",value:b.dataset.time,step:"900"},{name:"title",label:"Название занятия",type:"text",value:b.dataset.title},{name:"capacity",label:"Количество мест",type:"number",value:b.dataset.capacity,min:1,max:100}],v=>api("teacher_save_group_slot",{course:course(),id:b.dataset.overviewEditGroup,...v,capacity:Number(v.capacity)}))));
  overview.querySelectorAll("[data-overview-delete-group]").forEach(b=>b.addEventListener("click",async()=>{if(!confirm("Удалить групповое занятие и все записи на него?"))return;try{await api("teacher_save_group_slot",{course:course(),id:b.dataset.overviewDeleteGroup,operation:"delete"});await loadTab();}catch(e){alert(e.message);}}));
};

window.teacherAddSlot = async function (isGroup) {
  if (isGroup) { alert("Добавьте групповое занятие через раскрывающийся блок в расписании."); return; }
  const root=document.getElementById("content");
  let panel=document.getElementById("daily-slot-builder");
  if(panel){panel.remove();return;}
  panel=document.createElement("section");panel.id="daily-slot-builder";panel.className="admin-section";
  panel.innerHTML='<h3>Создать расписание на день</h3><p class="admin-hint">Укажите одну дату и добавьте нужное количество времён.</p><form id="daily-slots-form" class="admin-form"><label>Дата</label><input name="date" type="date" required><div id="daily-slot-times"></div><button type="button" id="daily-slot-add-time">＋ Добавить время</button><button type="submit">Создать слоты</button></form>';
  root.prepend(panel);
  const rows=panel.querySelector("#daily-slot-times");
  const addTime=()=>{const line=document.createElement("div");line.className="toolbar";line.style.margin="8px 0";line.innerHTML='<input type="time" step="900" value="10:00" required><button type="button" class="danger">Убрать</button>';line.querySelector("button").onclick=()=>line.remove();rows.append(line);};
  addTime();addTime();addTime();
  panel.querySelector("#daily-slot-add-time").onclick=addTime;
  panel.querySelector("#daily-slots-form").onsubmit=async e=>{e.preventDefault();const times=[...rows.querySelectorAll('input[type="time"]')].map(x=>x.value).filter(Boolean);if(!times.length){alert("Добавьте хотя бы одно время.");return;}try{const result=await api("teacher_save_individual_slots",{course:course(),date:e.currentTarget.elements.date.value,times});alert("Создано: "+result.created.length+". Уже существовало: "+result.skipped.length+".");await loadTab();}catch(err){alert(err.message);}};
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
  const target = document.getElementById("student-reset-password") ? document.getElementById("content") : (document.getElementById("admin-result") || document.getElementById("student-management-result") || document.getElementById("content"));
  if (!target) { alert(title + "\nЛогин: " + login + "\nВременный пароль: " + password); return; }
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
  if (target.id === "content") {
    const previous = target.querySelector(".credential-note");
    if (previous) previous.remove();
    target.prepend(box);
    box.scrollIntoView({behavior:"smooth",block:"start"});
  } else {
    target.replaceChildren(box);
  }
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
      return '<article class="admin-list-item student-overview-card">' +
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
          <form id="admin-course-form" class="admin-form">
            <label>Системный код (например, chemistry2)</label><input name="code" required pattern="[a-z][a-z0-9_-]{1,63}" placeholder="chemistry2">
            <label>Название для кабинета</label><input name="name" required maxlength="120" placeholder="Химия — дополнительный курс">
            <button type="submit">Создать предмет</button>
          </form>
        </section>
        <section class="admin-section">
          <h3>Добавить ученика</h3>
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
        </section>
        <section class="admin-section">
          <h3>Создать преподавателя</h3>
          <form id="admin-teacher-form" class="admin-form">
            <label>Логин</label><input name="login" required maxlength="190" placeholder="teacher.name">
            <label>Имя преподавателя</label><input name="displayName" required maxlength="190" placeholder="Имя Фамилия">
            <label>Уровень доступа</label><select name="role"><option value="teacher">Преподаватель</option>${window.teacherAccountType === "owner" ? '<option value="admin">Администратор</option>' : ""}</select>
            <label>Предметы преподавателя</label><div class="course-checks">${courseChecks("teacherCourse")}</div>
            <button type="submit">Создать аккаунт</button>
          </form>
        </section>
      </div>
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


/* Unified student workspace: one searchable list and one complete student card. */
const teacherLegacyLoadTab = window.loadTab;
window.loadTab = async function () {
  if (activeTab === "students") { await teacherRenderUnifiedStudents(); return; }
  await teacherLegacyLoadTab();
  if (activeTab === "student-management") {
    const root = document.getElementById("content");
    const back = document.createElement("button");
    back.type = "button"; back.textContent = "← Вернуться к ученикам";
    back.style.marginBottom = "16px";
    back.addEventListener("click", () => { activeTab = "students"; loadTab(); });
    root.prepend(back);
  }
};

async function teacherRenderUnifiedStudents() {
  const root = document.getElementById("content");
  document.getElementById("section-title").textContent = "Ученики";
  root.innerHTML = '<div class="empty">Загружаем учеников…</div>';
  try {
    const data = await api("teacher_admin_get_overview");
    const scoped = await api("teacher_get_students", {course: course()});
    const byId = new Map(scoped.students.map(s => [s.id, s]));
    const students = data.students.filter(s => byId.has(s.id));
    root.innerHTML = '<div class="student-list-head"><div><p class="admin-hint">Выберите ученика, чтобы открыть его личную карточку и все инструменты управления.</p></div><button type="button" id="student-add-new" class="student-add-button">＋ Добавить</button></div>' +
      '<section id="student-create-inline" class="admin-section hidden"><h3>Новый ученик</h3><p class="admin-hint">Создадим логин и временный пароль. При первом входе ученик задаст постоянный пароль.</p><form id="student-create-inline-form" class="admin-form"><label>ID ученика (логин)</label><input name="legacyId" required maxlength="100" placeholder="Например, 1042"><label>Имя ученика</label><input name="displayName" required maxlength="190" placeholder="Имя Фамилия"><label>Предметы</label><div class="course-checks">' + (data.courses||[]).map(c=>'<label><input type="checkbox" name="studentCourse" value="'+esc(c.code)+'"> '+esc(c.name)+'</label>').join("") + '</div><div class="toolbar"><button type="submit">Создать кабинет</button><button type="button" class="danger" id="student-create-cancel">Отмена</button></div></form></section>' +
      '<div class="student-search"><input id="student-search" type="search" placeholder="Поиск по имени или ID"></div>' +
      '<div id="unified-student-list" class="unified-student-list">' +
      (students.length ? students.map(s => {
        const c = byId.get(s.id) || {};
        return '<button type="button" class="unified-student-row" data-open-student="' + esc(s.id) + '">' +
          '<img src="' + esc(c.avatar_url || "default-avatar.svg") + '" alt="" class="student-list-avatar">' +
          '<span class="student-row-main"><strong>' + esc(s.display_name) + '</strong><small>ID ' + esc(s.legacy_id) + ' · ' + esc(s.courses || "Предметы не назначены") + '</small></span>' +
          '<span class="student-row-stat"><small>Прогресс</small><b>' + esc(c.progress ?? "—") + (c.progress !== null && c.progress !== undefined ? "%" : "") + '</b></span>' +
          '<span class="student-row-stat"><small>Уровень</small><b>' + esc(c.level || "—") + '</b></span>' +
          '<span class="student-row-stat"><small>Монеты</small><b>' + esc(s.coins ?? 0) + '</b></span>' +
          '<span class="student-row-arrow">›</span></button>';
      }).join("") : '<div class="empty">По выбранному предмету учеников пока нет.</div>') + '</div>';
    document.getElementById("student-add-new").addEventListener("click", () => { const form=document.getElementById("student-create-inline"); form.classList.toggle("hidden"); if(!form.classList.contains("hidden"))form.scrollIntoView({behavior:"smooth",block:"nearest"}); });
     document.getElementById("student-create-cancel").addEventListener("click",()=>document.getElementById("student-create-inline").classList.add("hidden"));
     document.getElementById("student-create-inline-form").addEventListener("submit",async e=>{e.preventDefault();const f=e.currentTarget,courseCodes=[...f.querySelectorAll('input[name="studentCourse"]:checked')].map(x=>x.value);const btn=f.querySelector('[type="submit"]');btn.disabled=true;try{const result=await api("teacher_admin_create_student",{legacyId:f.elements.legacyId.value.trim(),displayName:f.elements.displayName.value.trim(),courseCodes});await teacherRenderUnifiedStudents();showAdminCredential("Кабинет ученика создан",result.student.legacyId,result.temporaryPassword);}catch(err){alert(err.message);btn.disabled=false;}});
    const search = document.getElementById("student-search");
    search.addEventListener("input", () => {
      const q = search.value.trim().toLocaleLowerCase("ru");
      root.querySelectorAll("[data-open-student]").forEach(row => {
        row.hidden = !row.textContent.toLocaleLowerCase("ru").includes(q);
      });
    });
    root.querySelectorAll("[data-open-student]").forEach(b => b.addEventListener("click", () => teacherOpenStudentCard(b.dataset.openStudent)));
  } catch (e) { root.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; }
}

async function teacherOpenStudentCard(studentId) {
  const root = document.getElementById("content");
  root.innerHTML = '<div class="empty">Открываем карточку ученика…</div>';
  try {
    const d = await api("teacher_admin_get_student_detail", {studentId});
    const s = d.student;
    const avatar = s.avatar_url || "default-avatar.svg";
    const rawLessonLink = String(s.legacy_lesson_link || "").trim();
    const personalLessonLink = rawLessonLink.startsWith("https://") || rawLessonLink.startsWith("http://") ? rawLessonLink : ""
    const courseOptions = d.courses.map(c => '<option value="' + esc(c.code) + '">' + esc(c.name) + '</option>').join("");
    const progressCards = d.courses.map(c => '<article class="student-detail-stat"><small>' + esc(c.name) + '</small><div class="student-editable"><strong class="student-inline-value">' + esc(c.progress ?? 0) + '%</strong><button type="button" class="student-edit-icon" data-edit-progress-field="' + esc(c.code) + '" data-field="progress" aria-label="Изменить прогресс" title="Изменить">✎</button></div><div class="student-editable"><span class="student-inline-value">Уровень: ' + esc(c.level || "не указан") + '</span><button type="button" class="student-edit-icon" data-edit-progress-field="' + esc(c.code) + '" data-field="level" aria-label="Изменить уровень" title="Изменить">✎</button></div></article>').join("");
    const lessonRows = d.lessons.length ? '<div class="student-lesson-grid">' + d.lessons.map(l => '<article class="student-lesson-tile"><div class="student-lesson-tile-top"><div class="student-editable"><strong class="student-inline-value">Урок ' + esc(l.lesson_number) + '</strong><button type="button" class="student-edit-icon" data-lesson-field="lesson_number" data-lesson-id="' + esc(l.id) + '" aria-label="Изменить номер урока" title="Изменить">✎</button></div><small>' + esc(l.course) + '</small></div><div class="student-editable student-lesson-title"><span class="student-inline-value">' + esc(l.title || "Без названия") + '</span><button type="button" class="student-edit-icon" data-lesson-field="title" data-lesson-id="' + esc(l.id) + '" aria-label="Изменить тему урока" title="Изменить">✎</button></div><div class="student-lesson-resource"><div class="student-editable"><span class="student-inline-value">' + (l.lesson_url ? '<a class="student-resource-button" href="' + esc(l.lesson_url) + '" target="_blank" rel="noopener">Открыть ссылку</a>' : '<span class="student-resource-missing">Добавить презентацию</span>') + '</span><button type="button" class="student-edit-icon" data-lesson-field="lesson_url" data-lesson-id="' + esc(l.id) + '" aria-label="Изменить ссылку на презентацию" title="Изменить">✎</button></div><div class="student-editable"><span class="student-inline-value">' + (l.homework_url ? '<a class="student-resource-button" href="' + esc(l.homework_url) + '" target="_blank" rel="noopener">Домашнее задание</a>' : '<span class="student-resource-missing">Добавить ДЗ</span>') + '</span><button type="button" class="student-edit-icon" data-lesson-field="homework_url" data-lesson-id="' + esc(l.id) + '" aria-label="Изменить ссылку на домашнее задание" title="Изменить">✎</button></div></div></article>').join("") + '</div>' : "";
    const bookingRows = d.bookings.map(b => { const dateParts=String(b.display_date_text||"").match(/^(\d{1,2})[.](\d{1,2})[.](\d{4})$/); const dateValue=dateParts?dateParts[3]+"-"+dateParts[2].padStart(2,"0")+"-"+dateParts[1].padStart(2,"0"):String(b.starts_at||"").slice(0,10); const timeValue=String(b.display_time_text||b.starts_at||"").match(/(\d{2}):(\d{2})/)?.[0]||"12:00"; const label=b.status==="cancelled"?"Отменено":b.status==="missed"?"Не состоялось":b.status==="completed"?"Состоялось":new Date(b.starts_at).getTime()<Date.now()?"Состоялось":"Предстоит"; return '<article class="student-detail-item"><strong>'+esc(b.display_date_text||b.starts_at)+' · '+esc(b.display_time_text||"") + '</strong><div class="admin-hint">'+esc(b.course)+' · '+esc(label)+'</div><details class="booking-edit"><summary class="student-edit-icon" title="Изменить запись" aria-label="Изменить запись">✎</summary><form class="admin-form" data-booking-form="'+esc(b.id)+'"><label>Дата</label><input name="date" type="date" required value="'+esc(dateValue)+'"><label>Время</label><input name="time" type="time" required value="'+esc(timeValue)+'"><label>Статус</label><select name="status"><option value="booked" '+(b.status==="booked"?"selected":"")+'>Предстоит</option><option value="completed" '+(b.status==="completed"?"selected":"")+'>Состоялось</option><option value="missed" '+(b.status==="missed"?"selected":"")+'>Не состоялось</option><option value="cancelled" '+(b.status==="cancelled"?"selected":"")+'>Отменено</option></select><div class="toolbar"><button type="submit">Сохранить</button><button type="button" class="danger" data-booking-delete="'+esc(b.id)+'">Удалить запись</button></div></form></details></article>'; }).join("");
    root.innerHTML = '<div class="student-card-toolbar"><button type="button" id="student-back">← Все ученики</button><button type="button" class="danger" id="student-reset-password">Сбросить пароль</button></div>' +
      '<section class="student-profile-head"><div class="student-avatar-editor"><img id="student-detail-avatar" src="' + esc(avatar) + '" alt="Аватар ученика"><label class="student-avatar-pencil" for="student-avatar-file" aria-label="Изменить аватар" title="Изменить аватар">✎</label><input id="student-avatar-file" type="file" accept="image/jpeg,image/png,image/webp" hidden></div><div><div class="student-editable student-name-line"><h2 class="student-inline-value">' + esc(s.display_name) + '</h2><button type="button" class="student-edit-icon" data-student-field="displayName" aria-label="Изменить имя" title="Изменить">✎</button></div><p class="student-editable"><span class="student-inline-value">ID / логин: <b>' + esc(s.legacy_id) + '</b></span><button type="button" class="student-edit-icon" data-student-field="legacyId" aria-label="Изменить логин" title="Изменить">✎</button><span> · ' + (Number(s.is_active) ? 'Активный аккаунт' : 'Аккаунт отключён') + '</span></p><p>' + esc(d.courses.map(c => c.name).join(", ") || "Предметы не назначены") + '</p><div class="student-avatar-actions"><button type="button" class="student-subtle-link" id="student-avatar-reset">Вернуть стандартную аватарку</button><small id="student-avatar-status" class="admin-hint">JPG, PNG или WEBP, до 1,5 МБ.</small></div><div class="student-badges-admin"><strong>Достижения</strong><span class="admin-hint">Добавлено уроков: ' + esc(d.lesson_count || 0) + '</span><div class="student-badge-controls"><label><input type="checkbox" data-student-badge="trial_lesson"' + (d.badges.some(b=>b.badge_key==='trial_lesson')?' checked':'') + '> Пробный урок</label><label><input type="checkbox" data-student-badge="level_up"' + (d.badges.some(b=>b.badge_key==='level_up')?' checked':'') + '> Повышение уровня</label></div><div class="student-badge-strip">' + teacherBuildBadgeStrip(d.lesson_count || 0,d.badges || []) + '</div></div></div></section>' +
      '<section class="student-detail-section"><h3>Личная информация и показатели</h3><div class="student-detail-stats">' +
      '<article class="student-detail-stat"><small>Монеты</small><div class="student-editable"><strong class="student-inline-value">' + esc(s.coins) + '</strong><button type="button" class="student-edit-icon" data-student-field="coins" aria-label="Изменить количество монет" title="Изменить">✎</button></div></article>' +
      '<article class="student-detail-stat"><small>Осталось уроков</small><div class="student-editable"><strong class="student-inline-value">' + esc(s.lessons_remaining ?? "—") + '</strong><button type="button" class="student-edit-icon" data-student-field="lessonsRemaining" aria-label="Изменить количество уроков" title="Изменить">✎</button></div></article>' + '<article class="student-detail-stat"><small>Ссылка на урок</small><div class="student-editable"><span class="student-inline-value">' + (personalLessonLink ? '<a href="' + esc(personalLessonLink) + '" target="_blank" rel="noopener">Открыть ссылку</a>' : '<span class="admin-hint">Не назначена</span>') + '</span><button type="button" class="student-edit-icon" data-student-field="lessonLink" aria-label="Изменить ссылку" title="Изменить">✎</button></div></article>' + progressCards + '</div></section>' +
      '<section class="student-detail-section"><div class="student-section-heading student-lessons-heading"><button type="button" id="student-toggle-lesson-tools" class="student-add-button">＋ Добавить</button><div><h3>Уроки</h3><p class="admin-hint">Уроки, презентации и домашние задания этого ученика.</p></div></div>' +
      (lessonRows || '<div class="admin-hint">Пока нет назначенных уроков.</div>') +
      '<details class="student-lesson-tools" id="student-lesson-tools"><div class="student-lesson-tools-inner"><h4>Новый урок этому ученику</h4><form id="student-new-lesson" class="admin-form">' +
      '<label>Предмет</label><select name="course" required>' + courseOptions + '</select><label>Номер урока</label><input name="number" required placeholder="Например, 1"><label>Название</label><input name="title" placeholder="Тема урока"><label>Ссылка на презентацию</label><input name="lessonUrl" type="url" placeholder="https://…"><label>Ссылка на домашнее задание</label><input name="homeworkUrl" type="url" placeholder="https://…"><button type="submit">Создать и назначить ученику</button></form>' +
      '<h4>Назначить существующий урок</h4><div class="toolbar"><select id="existing-lesson-course">' + courseOptions + '</select><select id="existing-lesson-choice"><option value="">Сначала выберите предмет</option></select><button type="button" id="assign-existing-lesson">Назначить</button></div></div></details></section>' +
      '' +
      '<section class="student-detail-section"><h3>История записей на занятия</h3>' + (bookingRows || '<div class="admin-hint">Записей пока нет.</div>') + '</section>';
    document.getElementById("student-back").addEventListener("click", () => loadTab());
    root.querySelectorAll("[data-student-badge]").forEach(input => input.addEventListener("change", async () => {
      input.disabled = true;
      try {
        await api("teacher_admin_set_badge", {studentId:s.id,badgeKey:input.dataset.studentBadge,enabled:input.checked});
        await teacherOpenStudentCard(studentId);
      } catch (e) { input.checked = !input.checked; input.disabled = false; alert(e.message); }
    }));

    const inlineEdit = (button, currentValue, type, save) => {
      const wrapper = button.closest(".student-editable");
      const valueElement = wrapper?.querySelector(".student-inline-value");
      if (!wrapper || !valueElement || button.dataset.inlineEditing === "1") return;
      wrapper.querySelectorAll(".student-inline-form").forEach(existing => existing.remove());
      button.dataset.inlineEditing = "1";
      button.hidden = true;
      const form = document.createElement("div");
      form.className = "student-inline-form";
      const inputType = type === "url" ? "text" : type;
      form.innerHTML = '<input class="student-inline-input" type="' + inputType + '"' + (type === "url" ? ' inputmode="url" placeholder="https://…"' : '') + ' value="' + esc(currentValue ?? "") + '" aria-label="Новое значение"><button type="button" class="student-inline-save">Сохранить</button><button type="button" class="student-inline-cancel">Отмена</button>';
      valueElement.replaceWith(form);
      const input = form.querySelector("input");
      const cancel = form.querySelector(".student-inline-cancel");
      const submit = form.querySelector(".student-inline-save");
      input.focus(); input.select?.();
      cancel.addEventListener("click", () => {
        form.replaceWith(valueElement);
        button.hidden = false;
        button.dataset.inlineEditing = "0";
      });
      const saveValue = async () => {
        if (submit.disabled) return;
        submit.disabled = true; submit.textContent = "Сохраняем…";
        try {
          let nextValue = input.value.trim();
          if (type === "url" && nextValue && !/^https?:\/\//i.test(nextValue)) nextValue = "https://" + nextValue;
          await save(nextValue);
          button.dataset.inlineEditing = "0";
          await teacherOpenStudentCard(studentId);
        } catch (e) { submit.disabled = false; submit.textContent = "Сохранить"; alert(e.message); }
      };
      submit.addEventListener("click", saveValue);
      input.addEventListener("keydown", event => {
        if (event.key === "Enter") { event.preventDefault(); saveValue(); }
        if (event.key === "Escape") { event.preventDefault(); cancel.click(); }
      });
    };
    const updateStudent = async patch => api("teacher_admin_update_student", {
      studentId:s.id, legacyId:patch.legacyId ?? s.legacy_id, displayName:patch.displayName ?? s.display_name,
      coins:Number(patch.coins ?? s.coins ?? 0), lessonsRemaining:patch.lessonsRemaining ?? (s.lessons_remaining ?? ""),
      courseCodes:d.courses.map(c=>c.code)
    });
    root.querySelectorAll("[data-student-field]:not([data-student-field=\"lessonLink\"])").forEach(button => button.addEventListener("click", () => {
      const field = button.dataset.studentField;
      const current = field === "displayName" ? s.display_name : field === "legacyId" ? s.legacy_id : field === "coins" ? s.coins : s.lessons_remaining;
      const inputType = field === "coins" || field === "lessonsRemaining" ? "number" : "text";
      inlineEdit(button, current, inputType, value => {
        if (field === "coins" && (!/^\d+$/.test(value.trim()) || Number(value) > 1000000)) throw new Error("Введите целое число монет от 0 до 1 000 000.");
        if (field === "lessonsRemaining" && value.trim() !== "" && (!/^\d+$/.test(value.trim()) || Number(value) > 10000)) throw new Error("Введите целое число от 0 до 10 000 или оставьте поле пустым.");
        return updateStudent({[field]:field === "lessonsRemaining" ? value.trim() : field === "coins" ? Number(value) : value.trim()});
      });
    }));
    root.querySelectorAll("[data-edit-progress-field]").forEach(button => button.addEventListener("click", () => {
      const c = d.courses.find(x => x.code === button.dataset.editProgressField); if (!c) return;
      const field = button.dataset.field, current = field === "progress" ? c.progress ?? 0 : c.level || "";
      inlineEdit(button, current, field === "progress" ? "number" : "text", value => {
        if (field === "progress" && (!/^\d+(?:\\.\d+)?$/.test(value.trim()) || Number(value) < 0 || Number(value) > 100)) throw new Error("Прогресс должен быть от 0 до 100.");
        return api("teacher_update_progress", {course:c.code,studentProfileId:s.id,progress:Number(field === "progress" ? value : c.progress ?? 0),level:field === "level" ? value.trim() : (c.level || ""),schoolRank:c.school_rank || "",schoolTopText:c.school_top_text || ""});
      });
    }));
    root.querySelectorAll("[data-student-field='lessonLink']").forEach(button => button.addEventListener("click", () => {
      inlineEdit(button, s.legacy_lesson_link || "", "url", value => api("teacher_admin_update_student_lesson_link", {studentId:s.id,lessonLink:value.trim()}));
    }));
    root.querySelectorAll("[data-lesson-field]").forEach(button => button.addEventListener("click", () => {
      const lesson = d.lessons.find(item => String(item.id) === button.dataset.lessonId); if (!lesson) return;
      const field = button.dataset.lessonField;
      const current = field === "lesson_number" ? lesson.lesson_number : field === "title" ? lesson.title : field === "lesson_url" ? lesson.lesson_url : lesson.homework_url;
      inlineEdit(button, current || "", field.endsWith("_url") ? "url" : "text", value => api("teacher_save_lesson", {
        course:lesson.course,id:lesson.id,lessonNumber:field === "lesson_number" ? value.trim() : lesson.lesson_number,
        title:field === "title" ? value.trim() : (lesson.title || ""),subject:lesson.subject_label || "",
        lessonUrl:field === "lesson_url" ? value.trim() : (lesson.lesson_url || ""),
        homeworkUrl:field === "homework_url" ? value.trim() : (lesson.homework_url || "")
      }));
    }));
    document.getElementById("student-toggle-lesson-tools").addEventListener("click", () => {
      const details = document.getElementById("student-lesson-tools");
      details.open = !details.open;
      if (details.open) details.scrollIntoView({behavior:"smooth",block:"nearest"});
    });

    document.getElementById("student-reset-password").addEventListener("click", async () => {
      if (!confirm("Сбросить пароль ученика? Все его активные сессии завершатся.")) return;
      try {
        const result = await api("teacher_admin_reset_student_password", {studentId:s.id});
        if (!result || !result.temporaryPassword) throw new Error("Сервер не вернул временный пароль. Не удалось подтвердить сброс — попробуйте ещё раз.");
        showAdminCredential("Временный пароль ученика", s.legacy_id, result.temporaryPassword);
      } catch (e) { alert(e.message); }
    });
    root.querySelectorAll("[data-booking-form]").forEach(form => form.addEventListener("submit",async event=>{event.preventDefault();const b=form.querySelector('[type="submit"]');b.disabled=true;try{await api("teacher_admin_update_booking",{studentId:s.id,bookingId:form.dataset.bookingForm,date:form.elements.date.value,time:form.elements.time.value,status:form.elements.status.value});await teacherOpenStudentCard(studentId);}catch(e){b.disabled=false;alert(e.message);}}));
    root.querySelectorAll("[data-booking-delete]").forEach(button=>button.addEventListener("click",async()=>{if(!confirm("Удалить эту запись из истории ученика?"))return;button.disabled=true;try{await api("teacher_admin_delete_booking",{studentId:s.id,bookingId:button.dataset.bookingDelete});await teacherOpenStudentCard(studentId);}catch(e){button.disabled=false;alert(e.message);}}));
    document.getElementById("student-avatar-file").addEventListener("change", async event => {
      const file = event.target.files && event.target.files[0]; if (!file) return;
      const status = document.getElementById("student-avatar-status");
      if (file.size > 1.5 * 1024 * 1024) { status.textContent = "Файл больше 1,5 МБ."; return; }
      try {
        const image = await new Promise((resolve,reject) => { const reader = new FileReader(); reader.onload=()=>resolve(String(reader.result||"")); reader.onerror=()=>reject(new Error("Не удалось прочитать файл.")); reader.readAsDataURL(file); });
        const result = await api("teacher_admin_update_student_avatar", {studentId:s.id,image});
        document.getElementById("student-detail-avatar").src = result.avatarUrl + "?v=" + Date.now();
        status.textContent = "Аватар обновлён.";
      } catch (e) { status.textContent = e.message; }
    });
    document.getElementById("student-avatar-reset").addEventListener("click", async () => {
      if (!confirm("Вернуть ученику стандартную нейтральную аватарку?")) return;
      try { await api("teacher_admin_update_student_avatar", {studentId:s.id,reset:true}); document.getElementById("student-detail-avatar").src = "default-avatar.svg"; document.getElementById("student-avatar-status").textContent = "Установлена стандартная аватарка."; }
      catch (e) { alert(e.message); }
    });
    document.getElementById("student-new-lesson").addEventListener("submit", async event => {
      event.preventDefault(); const f = new FormData(event.currentTarget);
      try {
        await api("teacher_save_lesson", {course:f.get("course"),lessonNumber:f.get("number"),title:f.get("title"),lessonUrl:f.get("lessonUrl"),homeworkUrl:f.get("homeworkUrl"),assignedStudentIds:[s.id]});
        await teacherOpenStudentCard(studentId);
      } catch (e) { alert(e.message); }
    });
    const courseSelect = document.getElementById("existing-lesson-course");
    const lessonSelect = document.getElementById("existing-lesson-choice");
    const loadExistingLessons = async () => {
      lessonSelect.innerHTML = '<option value="">Загружаем уроки…</option>';
      try {
        const list = await api("teacher_get_content", {course:courseSelect.value});
        lessonSelect.innerHTML = '<option value="">Выберите урок</option>' + list.lessons.map(l => '<option value="' + esc(l.id) + '">' + esc(l.lesson_number) + ' · ' + esc(l.title || "Без названия") + '</option>').join("");
      } catch (e) { lessonSelect.innerHTML = '<option value="">Не удалось загрузить уроки</option>'; }
    };
    courseSelect.addEventListener("change", loadExistingLessons);
    document.getElementById("assign-existing-lesson").addEventListener("click", async () => {
      if (!lessonSelect.value) { alert("Выберите урок."); return; }
      try {
        const result = await api("teacher_assign_lesson_to_student", {studentId:s.id,lessonId:lessonSelect.value});
        alert(result.alreadyGlobal ? "Этот урок уже доступен всем ученикам выбранного предмета." : "Урок назначен ученику.");
        await teacherOpenStudentCard(studentId);
      } catch (e) { alert(e.message); }
    });
    if (courseSelect.value) await loadExistingLessons();
  } catch (e) { root.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; }
}



(function addStudentWorkspaceStyles(){
  if(document.getElementById("student-workspace-styles")) return;
  const style=document.createElement("style");style.id="student-workspace-styles";
  style.textContent=`
    .wrap button:not(.danger):not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link){position:relative;overflow:hidden;background:linear-gradient(135deg,#176fe5 0%,#399be9 42%,#8b8ce8 100%);color:#fff;border:1px solid #ffffff80;box-shadow:inset 0 1px 0 #ffffff66,0 5px 15px #2469a326}
    .wrap button:not(.danger):not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link)::after{content:"";position:absolute;inset:-50% auto -50% -60%;width:34%;transform:skewX(-22deg);background:linear-gradient(90deg,transparent,#ffffffa8,transparent);transition:left .65s ease;pointer-events:none}
    .wrap button:not(.danger):not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link):hover::after{left:130%}
    .wrap button:not(.danger):not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link):hover{transform:translateY(-1px)}
    .student-badges-admin{margin-top:14px;padding:12px 14px;border:1px solid #dce8f8;border-radius:16px;background:linear-gradient(135deg,#f8fbff,#edf5ff);max-width:560px}.student-badge-controls{display:flex;gap:14px;flex-wrap:wrap;margin:8px 0}.student-badge-controls label{display:flex;align-items:center;gap:6px;font-size:13px}.student-badge-strip{display:flex;gap:7px;flex-wrap:wrap}.student-badge-strip span{display:grid;place-items:center;width:32px;height:32px;border-radius:50%;background:linear-gradient(145deg,#fff,#e4efff);box-shadow:0 3px 9px #1c579022;font-size:18px}.student-list-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px}
    .student-search{margin:12px 0 18px}.student-search input{width:100%;max-width:460px}
    .unified-student-list{display:grid;gap:9px}
    .unified-student-row{display:grid;grid-template-columns:48px minmax(160px,1fr) repeat(3,minmax(76px,auto)) 18px;align-items:center;gap:14px;width:100%;text-align:left;padding:15px 18px;background:linear-gradient(120deg,#fff,#fbfdff);color:#29465e;border:1px solid #e6edf3;border-radius:16px;box-shadow:0 3px 12px rgba(32,76,121,.045)}
    .unified-student-row:hover{border-color:#b9d1e3;background:#fafdff}
    .student-list-avatar{width:44px;height:44px;object-fit:cover;border-radius:13px;background:#e8f0f8;flex:none}
    .student-row-main{display:grid;gap:4px;min-width:120px}.student-row-main strong{font-size:15px;color:#213e55}.student-row-main small,.student-row-stat small{color:#71869a;font-size:12px;line-height:1.45}
    .student-row-stat{display:grid;gap:4px;min-width:0;padding:7px 10px;border-radius:10px;background:#f4f7fa;text-align:center}.student-row-stat b{font-size:14px;color:#31536d}
    .student-row-arrow{font-size:23px;color:#8aa2b8}
    .student-card-toolbar{display:flex;gap:9px;flex-wrap:wrap;margin-bottom:16px}
    #content button:not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link):not(.danger){position:relative;overflow:hidden;background:linear-gradient(135deg,#176fe5 0%,#399be9 42%,#8b8ce8 100%);color:#fff;border:1px solid #ffffff80;box-shadow:inset 0 1px 0 #ffffff66,0 5px 15px #2469a326}
    #content button:not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link):not(.danger)::after{content:"";position:absolute;inset:-50% auto -50% -60%;width:34%;transform:skewX(-22deg);background:linear-gradient(90deg,transparent,#ffffffa8,transparent);transition:left .65s ease;pointer-events:none}
    #content button:not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link):not(.danger):hover::after{left:130%}
    #content button:not(.student-edit-icon):not(.student-inline-cancel):not(.student-subtle-link):not(.danger):hover{transform:translateY(-1px)}
    .student-editable{display:flex;align-items:center;gap:6px;min-width:0;flex-wrap:wrap}
    .student-detail-item .student-editable{display:grid;grid-template-columns:28px minmax(0,1fr);align-items:center;justify-content:start;gap:8px;margin:5px 0}
    .student-detail-item .student-edit-icon{grid-column:1;grid-row:1}
    .student-detail-item .student-inline-value{grid-column:2;grid-row:1;min-width:0;overflow-wrap:anywhere}
    .student-inline-form{flex:1 1 100%;order:3}
    .student-resource-button{position:relative;display:inline-flex;align-items:center;justify-content:center;min-height:34px;padding:7px 13px;border:1px solid rgba(255,255,255,.82);border-radius:10px;background:linear-gradient(135deg,#d9f3ff 0%,#8bc9ff 38%,#b5a8ff 72%,#e7f7ff 100%);color:#164d83;font-weight:700;text-decoration:none;box-shadow:inset 0 1px 0 #ffffffd9,0 5px 14px #397bb326;overflow:hidden}
    .student-resource-button::after{content:"";position:absolute;inset:-40% auto -40% -55%;width:35%;transform:skewX(-22deg);background:linear-gradient(90deg,transparent,#ffffffb8,transparent);transition:left .65s ease}
    .student-resource-button:hover::after{left:130%}
    .student-resource-button:hover{transform:translateY(-1px);color:#103f70}
    .student-name-line{gap:8px}.student-name-line h2{margin:0}
    .student-edit-icon{display:inline-flex;align-items:center;justify-content:center;width:25px;height:25px;min-width:25px;padding:0;border:1px solid #dce8f5;border-radius:7px;background:#f7fbff;color:#557a9e;font-size:16px;line-height:1;box-shadow:none}
    .student-edit-icon:hover{background:#eaf4ff;color:#176fe5;transform:none}
    .student-inline-form{display:flex;align-items:center;gap:6px;flex-wrap:wrap;width:100%;margin:3px 0}
    .student-inline-input{min-width:90px;max-width:260px;padding:7px 9px!important;border-radius:8px!important}
    .student-inline-save,.student-inline-cancel{padding:7px 10px!important;border-radius:8px!important;font-size:12px}
    .student-inline-cancel{background:#eef3f8;color:#49647c}
    .student-profile-head{display:flex;align-items:center;gap:20px;padding:22px;background:#fff;border:1px solid #e1edf9;border-radius:18px;margin-bottom:16px}
    .student-avatar-editor{position:relative;width:104px;height:104px;flex:none}
    .student-profile-head .student-avatar-editor>img{width:104px;height:104px;object-fit:cover;border-radius:50%;background:#e8f0f8}
    .student-avatar-pencil{position:absolute;right:-3px;bottom:1px;display:grid;place-items:center;width:30px;height:30px;border:2px solid #fff;border-radius:50%;background:#176fe5;color:#fff;font-size:17px;cursor:pointer;box-shadow:0 3px 10px #173e6325}
    .student-avatar-actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:8px}
    .student-subtle-link{padding:0!important;background:transparent!important;color:#6b8298!important;font-size:12px!important;font-weight:500!important;box-shadow:none!important;text-decoration:underline}
    .student-subtle-link:hover{transform:none!important}
    .student-profile-head>img{width:104px;height:104px;object-fit:cover;border-radius:50%;background:#e8f0f8;flex:none}
    .student-profile-head h2{margin:0 0 7px}.student-profile-head p{margin:5px 0;color:#627d95}
    .student-detail-section{background:linear-gradient(145deg,#ffffff 0%,#f8fbff 62%,#f0f7ff 100%);border:1px solid #dceafa;border-radius:18px;padding:20px;margin:14px 0;box-shadow:0 10px 28px #285b8810}
    .student-detail-section h3{margin:0 0 14px}
    .student-lessons-heading{justify-content:flex-start!important;gap:14px}.student-lessons-heading>div{order:2}.student-lessons-heading>#student-toggle-lesson-tools{order:1}.student-section-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:12px}
    .student-section-heading h3{margin:0 0 5px}
    .student-add-button{border:1px solid #b8d5f4;background:#f1f7ff;color:#176fe5;border-radius:11px;padding:9px 14px;font-weight:600;white-space:nowrap}
    .student-lesson-tools{margin-top:12px;padding:12px 15px;border:1px dashed #cbdced;border-radius:14px;background:#f8fbff}
    .student-lesson-tools summary{cursor:pointer;color:#285d91;font-weight:600}
    .student-lesson-tools-inner{padding-top:14px}
    .student-lesson-tools-inner h4{margin:14px 0 9px}
    .student-detail-stat button{justify-self:start}
    .student-detail-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
    .student-detail-stat{display:grid;gap:8px;padding:14px;border:1px solid #e5eef8;border-radius:13px;background:#fbfdff}
    .student-detail-stat small,.student-detail-stat span{color:#71869a;font-size:13px}
    .student-detail-stat strong{font-size:24px;color:#176fe5}
    .student-lesson-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
    .student-lesson-tile{min-width:0;display:flex;flex-direction:column;gap:9px;padding:13px;border:1px solid #dceafa;border-radius:15px;background:linear-gradient(145deg,#fff 0%,#f7fbff 65%,#eef6ff 100%);box-shadow:0 6px 18px #285b8810;transition:transform .2s ease,box-shadow .2s ease}
    .student-lesson-tile:hover{transform:translateY(-2px);box-shadow:0 10px 24px #285b8818}
    .student-lesson-tile-top{display:flex;align-items:center;justify-content:space-between;gap:6px;min-width:0}
    .student-lesson-tile-top .student-editable{display:grid;grid-template-columns:22px minmax(0,1fr);gap:5px;align-items:center}
    .student-lesson-tile-top .student-edit-icon{grid-column:1;grid-row:1;width:21px;height:21px;min-width:21px}
    .student-lesson-tile-top .student-inline-value{grid-column:2;grid-row:1;font-size:14px}
    .student-lesson-tile-top small{font-size:10px;color:#7790a8;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .student-lesson-title{display:grid;grid-template-columns:22px minmax(0,1fr);gap:5px;align-items:start;min-height:34px}
    .student-lesson-title .student-edit-icon{grid-column:1;grid-row:1;width:21px;height:21px;min-width:21px}
    .student-lesson-title .student-inline-value{grid-column:2;grid-row:1;font-size:12px;line-height:1.35;overflow-wrap:anywhere}
    .student-lesson-resource{display:grid;gap:6px;margin-top:auto}
    .student-lesson-resource .student-editable{display:grid;grid-template-columns:22px minmax(0,1fr);gap:5px;align-items:center}
    .student-lesson-resource .student-edit-icon{grid-column:1;grid-row:1;width:21px;height:21px;min-width:21px}
    .student-lesson-resource .student-inline-value{grid-column:2;grid-row:1;min-width:0}
    .student-lesson-resource .student-inline-form{grid-column:2!important;grid-row:1!important;min-width:0;width:100%;margin:0}
    .student-lesson-resource .student-inline-input{box-sizing:border-box;width:100%;max-width:none;min-width:0}
    .student-lesson-resource a.student-resource-button{display:inline-flex!important;align-items:center!important;justify-content:center!important;box-sizing:border-box;width:100%;min-height:34px;padding:7px 12px!important;border:1px solid #b8d7f3!important;border-radius:10px!important;background:linear-gradient(135deg,#d9f3ff 0%,#8bc9ff 38%,#b5a8ff 72%,#e7f7ff 100%)!important;color:#164d83!important;font-size:12px!important;font-weight:700!important;line-height:1.25;text-decoration:none!important;text-align:center;white-space:normal;box-shadow:inset 0 1px 0 #ffffffd9,0 5px 14px #397bb326!important;cursor:pointer}
    .student-lesson-resource a.student-resource-button:hover{color:#103f70!important;filter:brightness(1.03);transform:translateY(-1px)}
    .student-resource-missing{font-size:10px;color:#91a2b3}
    .student-lesson-tile .student-inline-form{grid-column:1/-1}
.student-detail-item .student-inline-form{grid-column:1/-1}
    .student-detail-stats .student-inline-form{display:flex;flex-wrap:wrap;gap:6px;grid-column:1/-1;min-width:0}
    .student-detail-stats .student-inline-input{flex:1 1 100%;width:100%;min-width:0;box-sizing:border-box}
    .student-detail-stats .student-inline-form button{flex:1 1 auto;min-width:0}
    .student-detail-stats a.student-resource-button{display:inline-flex;align-items:center;justify-content:center;padding:7px 12px;border:1px solid #b8d7f3;border-radius:10px;background:#e4f4ff;color:#164d83;font-weight:700;text-decoration:none}
    @media(max-width:980px){.student-lesson-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
    @media(max-width:700px){.student-lesson-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:420px){.student-lesson-grid{grid-template-columns:1fr}}
    .student-detail-item{padding:12px 14px;border:1px solid #e5eef8;border-radius:12px;margin:9px 0;background:#fbfdff}
    .student-detail-item p{margin:7px 0;white-space:pre-wrap}
    .student-lesson-tools{margin-top:18px;padding:16px;border:1px dashed #cbdced;border-radius:14px;background:#f8fbff}
    .student-lesson-tools h4{margin:10px 0}
    .student-lesson-tools .admin-form{max-width:620px}
    .student-lesson-tools .toolbar select{max-width:250px;min-width:140px}
    .button-like{display:inline-flex;align-items:center;padding:10px 13px;border-radius:10px;background:#e6f1ff;color:#24547d;font-weight:700;cursor:pointer}
    .unified-student-row[hidden]{display:none}
    @media(max-width:700px){.unified-student-row{grid-template-columns:42px minmax(0,1fr) 18px;gap:9px;padding:12px}.unified-student-row .student-row-stat{grid-column:2;display:inline-flex;align-items:center;justify-content:space-between;text-align:left;padding:5px 9px}.student-row-main{min-width:0}.student-row-arrow{grid-column:3;grid-row:1}.student-profile-head{align-items:flex-start;flex-direction:column}.student-profile-head>img{width:84px;height:84px}}
  `;
  document.head.appendChild(style);
})();
