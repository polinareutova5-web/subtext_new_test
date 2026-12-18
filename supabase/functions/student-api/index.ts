import { createClient } from "npm:@supabase/supabase-js@2";

const allowedOrigins = (Deno.env.get("ALLOWED_ORIGINS") || "").split(",").map((v) => v.trim()).filter(Boolean);
function cors(req: Request) {
  const origin = req.headers.get("origin") || "";
  const allow = !allowedOrigins.length ? "*" : (allowedOrigins.includes(origin) ? origin : allowedOrigins[0]);
  return {
    "Access-Control-Allow-Origin": allow,
    "Access-Control-Allow-Headers": "authorization, apikey, x-client-info, content-type",
    "Access-Control-Allow-Methods": "GET, POST, OPTIONS",
    "Vary": "Origin",
  };
}
function reply(req: Request, body: Record<string, unknown>, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { ...cors(req), "Content-Type": "application/json; charset=utf-8" },
  });
}
function fail(message: string, status = 400) {
  return { success: false, error: message, status };
}
function cleanCourse(value: unknown) { return String(value || "").trim().toLowerCase().replace("español", "spanish"); }
function isoDate(value: string | null | undefined) { return value || ""; }
function b64Bytes(value: string) {
  const binary = atob(value);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

Deno.serve(async (req) => {
  if (req.method === "OPTIONS") return new Response("ok", { headers: cors(req) });
  if (req.method !== "GET" && req.method !== "POST") return reply(req, fail("Method not allowed", 405), 405);

  const supabaseUrl = Deno.env.get("SUPABASE_URL") || "";
  const serviceRole = Deno.env.get("SUPABASE_SERVICE_ROLE_KEY") || "";
  if (!supabaseUrl || !serviceRole) return reply(req, fail("Student API is not configured", 503), 503);

  const token = (req.headers.get("authorization") || "").replace(/^Bearer\s+/i, "").trim();
  if (!token) return reply(req, fail("Authentication required", 401), 401);

  const anonKey = Deno.env.get("SUPABASE_ANON_KEY") || "";
  if (!anonKey) return reply(req, fail("Student API is missing its public API key", 503), 503);
  const admin = createClient(supabaseUrl, serviceRole, { auth: { autoRefreshToken: false, persistSession: false } });
  const userDb = createClient(supabaseUrl, anonKey, {
    global: { headers: { Authorization: `Bearer ${token}` } },
    auth: { autoRefreshToken: false, persistSession: false },
  });
  const { data: authData, error: authError } = await admin.auth.getUser(token);
  if (authError || !authData.user) return reply(req, fail("Session expired. Please sign in again.", 401), 401);

  const { data: student, error: profileError } = await admin.from("student_profiles")
    .select("*").eq("auth_user_id", authData.user.id).eq("is_active", true).maybeSingle();
  if (profileError || !student) return reply(req, fail("Student profile not found", 403), 403);
  if (student.must_change_password === true) {
    return reply(req, fail("Please change your temporary password before using the student cabinet", 403), 403);
  }

  let input: Record<string, unknown> = {};
  if (req.method === "POST") {
    try { input = await req.json(); } catch { return reply(req, fail("Invalid JSON body"), 400); }
  }
  const params = new URL(req.url).searchParams;
  const action = String(input.action || params.get("action") || "get_cabinet");
  const courseCode = cleanCourse(input.course || params.get("course"));
  const studentId = student.id as string;

  const { data: enrollments, error: enrollError } = await admin.from("enrollments")
    .select("id,teacher_id,student_id,course_id,status,course_catalog(id,code,name),teacher_profiles(id,display_name)")
    .eq("student_id", studentId).eq("status", "active");
  if (enrollError) return reply(req, fail("Could not load enrolments", 500), 500);
  const activeEnrollments = enrollments || [];
  const selected = courseCode ? activeEnrollments.filter((e: any) => e.course_catalog?.code === courseCode) : activeEnrollments;
  const teacherIds = [...new Set(activeEnrollments.map((e: any) => e.teacher_id))];
  const courseIds = [...new Set(activeEnrollments.map((e: any) => e.course_id))];
  const selectedTeacherIds = [...new Set(selected.map((e: any) => e.teacher_id))];
  const selectedCourseIds = [...new Set(selected.map((e: any) => e.course_id))];
  const enrollmentIds = selected.map((e: any) => e.id);

  async function rows(table: string, query: (q: any) => any) {
    const result = await query(admin.from(table).select("*"));
    if (result.error) throw result.error;
    return result.data || [];
  }
  function hasEnrollment(teacherId: string, cId: string) {
    return selected.some((e: any) => e.teacher_id === teacherId && e.course_id === cId);
  }

  try {
    if (action === "get_cabinet" || action === "get_student" || action === "get_data") {
      const [progressRows, lessonsRows, materialsRows, shopRows, achievementRows, studentAchievementRows, scheduleRows, notificationRows, recipientRows] = await Promise.all([
        rows("course_progress", (q) => q.in("enrollment_id", enrollmentIds)),
        rows("lessons", (q) => q.in("teacher_id", selectedTeacherIds).in("course_id", selectedCourseIds)),
        rows("materials", (q) => q.in("teacher_id", selectedTeacherIds).in("course_id", selectedCourseIds).order("sort_order")),
        rows("shop_items", (q) => q.in("teacher_id", selectedTeacherIds).in("course_id", selectedCourseIds).eq("is_active", true).order("created_at")),
        rows("achievements", (q) => q.in("teacher_id", selectedTeacherIds).in("course_id", selectedCourseIds)),
        rows("student_achievements", (q) => q.eq("student_id", studentId)),
        rows("schedule_entries", (q) => q.in("enrollment_id", enrollmentIds).order("starts_at")),
        rows("notifications", (q) => q.in("teacher_id", teacherIds).order("created_at", { ascending: false }).limit(100)),
        rows("notification_recipients", (q) => q.eq("student_id", studentId)),
      ]);
      const lessonAssignments = lessonsRows.length ? await rows("lesson_assignments", (q) => q.in("lesson_id", lessonsRows.map((l: any) => l.id))) : [];
      const visibleLessons = lessonsRows.filter((l: any) => {
        const e = selected.find((x: any) => x.teacher_id === l.teacher_id && x.course_id === l.course_id);
        const assigned = lessonAssignments.filter((a: any) => a.lesson_id === l.id);
        return e && (!assigned.length || assigned.some((a: any) => a.student_id === studentId));
      });
      const visibleAchievements = achievementRows.filter((a: any) => studentAchievementRows.some((sa: any) => sa.achievement_id === a.id));
      const progressByCourse: Record<string, any> = {};
      for (const e of selected as any[]) {
        const p = progressRows.find((x: any) => x.enrollment_id === e.id);
        const code = e.course_catalog?.code || "";
        progressByCourse[code] = { progress: p?.progress ?? 0, level: p?.level || "", rank: p?.school_rank ?? null, topText: p?.school_top_text || "" };
      }
      const courses = [...new Set(activeEnrollments.map((e: any) => e.course_catalog?.code).filter(Boolean))];
      const current = selected[0] as any;
      const schedule = scheduleRows.map((s: any) => ({ date: s.starts_at, time: "", title: s.title || "Занятие", course: selected.find((e: any) => e.id === s.enrollment_id)?.course_catalog?.code || "", link: s.description || "" }));
      const notifications = notificationRows.filter((n: any) => (!n.course_id || selected.some((e: any) => e.teacher_id === n.teacher_id && e.course_id === n.course_id))).filter((n: any) => recipientRows.some((r: any) => r.notification_id === n.id));
      return reply(req, {
        success: true,
        user: {
          id: student.legacy_id, username: student.display_name, avatarUrl: student.avatar_url || "",
          coins: student.coins || 0, lessonsRemaining: student.lessons_remaining,
          courses,
          levels: Object.fromEntries(Object.entries(progressByCourse).map(([k,v]) => [k,v.level])),
          progress: Object.fromEntries(Object.entries(progressByCourse).map(([k,v]) => [k,v.progress])),
          progressByCourse: Object.fromEntries(Object.entries(progressByCourse).map(([k,v]) => [k,v.progress])),
          ranks: Object.fromEntries(Object.entries(progressByCourse).map(([k,v]) => [k,v.rank])),
          link: ""
        },
        progress: progressByCourse,
        lessons: visibleLessons.map((l: any) => ({ id:l.id, num:l.lesson_number, title:l.title || "", link:l.lesson_url || "", hwLink:l.homework_url || "", course: selected.find((e:any)=>e.teacher_id===l.teacher_id && e.course_id===l.course_id)?.course_catalog?.code || "" })),
        materials: materialsRows.map((m: any) => ({ id:m.id,title:m.title,link:m.url,sort:m.category || "",course:selected.find((e:any)=>e.teacher_id===m.teacher_id && e.course_id===m.course_id)?.course_catalog?.code || "" })),
        shop: shopRows.map((s: any) => ({ id:s.id,name:s.title,description:s.description || "",price:s.price,image:s.image_url || "",course:selected.find((e:any)=>e.teacher_id===s.teacher_id && e.course_id===s.course_id)?.course_catalog?.code || "" })),
        achievements: visibleAchievements.map((a: any) => ({ id:a.id,title:a.title,image:a.image_url || "",course:selected.find((e:any)=>e.teacher_id===a.teacher_id && e.course_id===a.course_id)?.course_catalog?.code || "" })),
        schedule, notifications: notifications.map((n: any) => ({ id:n.id,title:n.title,text:n.body,date:n.created_at,sound:n.sound,read:recipientRows.find((r:any)=>r.notification_id===n.id)?.read_at != null }))
      });
    }

    if (action === "get_notifications") {
      const [notifications, recipients] = await Promise.all([
        rows("notifications", (q) => q.in("teacher_id", teacherIds).order("created_at", { ascending: false }).limit(100)),
        rows("notification_recipients", (q) => q.eq("student_id", studentId)),
      ]);
      const list = notifications.filter((n: any) => (!n.course_id || activeEnrollments.some((e: any) => e.teacher_id === n.teacher_id && e.course_id === n.course_id)) && recipients.some((r: any) => r.notification_id === n.id));
      return reply(req, { success:true, notifications:list.map((n:any)=>({id:n.id,title:n.title,text:n.body,date:n.created_at,sound:n.sound,read:recipients.find((r:any)=>r.notification_id===n.id)?.read_at != null})) });
    }

    if (action === "mark_notifications_read") {
      const [notifications, recipients] = await Promise.all([
        rows("notifications", (q) => q.in("teacher_id", teacherIds)),
        rows("notification_recipients", (q) => q.eq("student_id", studentId)),
      ]);
      const relevant = notifications.filter((n:any)=>(!n.course_id || activeEnrollments.some((e:any)=>e.teacher_id===n.teacher_id && e.course_id===n.course_id)) && recipients.some((r:any)=>r.notification_id===n.id));
      for (const n of relevant) {
        const { error } = await admin.from("notification_recipients").update({ read_at:new Date().toISOString() }).eq("notification_id",n.id).eq("student_id",studentId);
        if(error) throw error;
      }
      return reply(req,{success:true});
    }

    if (action === "get_support") {
      const { data, error } = await admin.from("support_messages").select("id,question,answer,created_at,answered_at")
        .eq("student_id",studentId).order("created_at",{ascending:true});
      if(error) throw error;
      const unique = new Map<string, any>();
      for (const m of data || []) {
        const key = `${m.created_at}|${m.question}`;
        const existing = unique.get(key);
        if (!existing || (!existing.answer && m.answer)) unique.set(key, m);
      }
      return reply(req,{success:true,messages:[...unique.values()].map((m:any)=>({id:m.id,question:m.question,answer:m.answer||"",date:m.created_at}))});
    }

    if (action === "send_support") {
      const message = String(input.text || params.get("text") || "").trim();
      if (!message || message.length > 10000) return reply(req,fail("Введите сообщение (до 10 000 символов)"),400);
      if (!activeEnrollments.length) return reply(req,fail("У аккаунта нет активных предметов"),403);
      const createdAt = new Date().toISOString();
      const inserts = [...new Set(activeEnrollments.map((e:any)=>e.teacher_id))].map((teacherId)=>({teacher_id:teacherId,student_id:studentId,question:message,created_at:createdAt}));
      const { error } = await admin.from("support_messages").insert(inserts);
      if(error) throw error;
      const resendKey = Deno.env.get("RESEND_API_KEY");
      const supportFrom = Deno.env.get("SUPPORT_EMAIL_FROM");
      if(resendKey && supportFrom) {
        const teacherNames = [...new Set(activeEnrollments.map((e:any)=>e.teacher_profiles?.display_name).filter(Boolean))].join(", ");
        const mail = await fetch("https://api.resend.com/emails",{method:"POST",headers:{"Authorization":`Bearer ${resendKey}`,"Content-Type":"application/json"},body:JSON.stringify({from:supportFrom,to:["subtextschool@gmail.com"],subject:`Новое обращение Subtext · ученик ${student.legacy_id}`,text:`Ученик: ${student.display_name} (ID ${student.legacy_id})\nПреподаватели: ${teacherNames}\nДата: ${new Date().toLocaleString("ru-RU")}\n\n${message}`})});
        if(!mail.ok) console.error("Support notification email failed",await mail.text());
      }
      return reply(req,{success:true});
    }

    if (action === "get_slots") {
      const {data,error}=await admin.from("individual_slots").select("*").in("teacher_id",selectedTeacherIds).in("course_id",selectedCourseIds).eq("status","available").order("starts_at");
      if(error) throw error;
      return reply(req,{success:true,slots:(data||[]).filter((s:any)=>hasEnrollment(s.teacher_id,s.course_id)).map((s:any)=>({id:s.id,date:s.starts_at,time:"",status:s.status === "available" ? "free" : "booked"}))});
    }

    if (action === "book_slot") {
      const slotId=String(input.slotId||params.get("slotId")||"");
      const {data,error}=await userDb.rpc("student_book_individual_slot",{p_slot_id:slotId});
      if(error) return reply(req,fail(error.message,409),409);
      return reply(req,{success:true,...(data||{})});
    }

    if (action === "get_group_slots") {
      const {data,error}=await admin.from("group_slots").select("*").in("teacher_id",selectedTeacherIds).in("course_id",selectedCourseIds).eq("status","open").order("starts_at");
      if(error) throw error;
      const list=[];
      for(const s of (data||[]).filter((slot:any)=>hasEnrollment(slot.teacher_id,slot.course_id))){
        const {count}=await admin.from("group_bookings").select("*",{count:"exact",head:true}).eq("group_slot_id",s.id);
        list.push({id:s.id,title:s.title,date:s.starts_at,time:"",capacity:s.capacity,bookedCount:count||0});
      }
      return reply(req,{success:true,slots:list});
    }

    if (action === "book_group_slot") {
      const slotId=String(input.slotId||params.get("slotId")||"");
      const {data,error}=await userDb.rpc("student_book_group_slot",{p_slot_id:slotId});
      if(error) return reply(req,fail(error.message,409),409);
      return reply(req,{success:true,...(data||{})});
    }

    if (action === "submit_homework") {
      const course=cleanCourse(input.course);
      const enrollmentSet=activeEnrollments.filter((e:any)=>e.course_catalog?.code===course);
      if(!enrollmentSet.length) return reply(req,fail("Предмет не привязан к аккаунту"),403);
      const fileName=String(input.fileName||"").slice(0,255);
      const base64=String(input.fileBase64||"");
      let fileUrl="",storagePath="";
      if(base64){
        const bytes=b64Bytes(base64);
        if(bytes.byteLength>10*1024*1024) return reply(req,fail("Файл больше 10 МБ"),413);
        const safeName=fileName.replace(/[^a-zA-Z0-9._-]/g,"_").slice(-100)||"homework-file";
        storagePath=`${studentId}/${crypto.randomUUID()}-${safeName}`;
        const {error:uploadError}=await admin.storage.from("homework-submissions").upload(storagePath,bytes,{contentType:"application/octet-stream",upsert:false});
        if(uploadError) throw uploadError;
        fileUrl=storagePath;
      }
      const inserts=enrollmentSet.map((e:any)=>({teacher_id:e.teacher_id,student_id:studentId,course_id:e.course_id,lesson_number:String(input.lessonNum||"").slice(0,80),comment:String(input.text||"").slice(0,10000),file_name:fileName||null,file_url:fileUrl||null,storage_path:storagePath||null,status:"На проверке"}));
      const {error}=await admin.from("homework_submissions").insert(inserts);
      if(error) throw error;
      return reply(req,{success:true});
    }

    if (action === "buy_item") {
      const itemId=String(input.itemId || params.get("itemId") || "");
      if(!itemId) return reply(req,fail("Не выбран товар"),400);
      const {data:item,error:itemError}=await admin.from("shop_items").select("id,teacher_id,course_id").eq("id",itemId).eq("is_active",true).maybeSingle();
      if(itemError) throw itemError;
      if(!item || !activeEnrollments.some((e:any)=>e.teacher_id===item.teacher_id && e.course_id===item.course_id)) return reply(req,fail("Товар не найден"),404);
      const {data,error}=await userDb.rpc("student_purchase_shop_item",{p_item_id:item.id});
      if(error) return reply(req,fail(error.message,409),409);
      return reply(req,{success:true,purchase:data});
    }

    return reply(req,fail(`Unsupported action: ${action}`,404),404);
  } catch (error) {
    console.error("student-api error", action, error);
    return reply(req,fail("Не удалось выполнить запрос. Попробуйте ещё раз.",500),500);
  }
});
