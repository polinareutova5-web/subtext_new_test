import { createClient } from "npm:@supabase/supabase-js@2";

function corsHeaders(req: Request) {
  const allowed = (Deno.env.get("ALLOWED_ORIGINS") || "").split(",").map((v) => v.trim()).filter(Boolean);
  const origin = req.headers.get("origin") || "";
  return {
    "Access-Control-Allow-Origin": allowed.length ? (allowed.includes(origin) ? origin : allowed[0]) : "*",
    "Access-Control-Allow-Headers": "authorization, x-client-info, apikey, content-type, x-student-admin-token",
    "Access-Control-Allow-Methods": "POST, OPTIONS",
    "Vary": "Origin",
  };
}

function json(req: Request, body: Record<string, unknown>, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { ...corsHeaders(req), "Content-Type": "application/json; charset=utf-8" },
  });
}

async function syntheticEmail(legacyId: string): Promise<string> {
  const bytes = new TextEncoder().encode(legacyId.trim());
  const digest = await crypto.subtle.digest("SHA-256", bytes);
  const hex = Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, "0")).join("");
  return `student-${hex}@students.subtext.invalid`;
}

Deno.serve(async (req) => {
  if (req.method === "OPTIONS") return new Response("ok", { headers: corsHeaders(req) });
  if (req.method !== "POST") return json(req, { success: false, error: "Method not allowed" }, 405);

  const supabaseUrl = Deno.env.get("SUPABASE_URL");
  const serviceRoleKey = Deno.env.get("SUPABASE_SERVICE_ROLE_KEY");
  const anonKey = Deno.env.get("SUPABASE_ANON_KEY");
  if (!supabaseUrl || !serviceRoleKey || !anonKey) {
    return json(req, { success: false, error: "Student authentication is not configured" }, 503);
  }

  let body: { action?: string; id?: string; password?: string };
  try {
    body = await req.json();
  } catch {
    return json(req, { success: false, error: "Invalid JSON body" }, 400);
  }

  const action = String(body.action || "");
  const legacyId = String(body.id || "").trim();
  const password = String(body.password || "");
  if (!legacyId || legacyId.length > 128) {
    return json(req, { success: false, error: "Enter your student ID and password" }, 400);
  }

  const admin = createClient(supabaseUrl, serviceRoleKey, {
    auth: { autoRefreshToken: false, persistSession: false },
  });

  if (action === "set_password") {
    const expectedToken = Deno.env.get("STUDENT_PASSWORD_ADMIN_TOKEN");
    const suppliedToken = req.headers.get("x-student-admin-token") || "";
    if (!expectedToken) {
      return json(req, { success: false, error: "Password administration is not configured" }, 503);
    }
    const expectedBytes = new TextEncoder().encode(expectedToken || "");
    const suppliedBytes = new TextEncoder().encode(suppliedToken);
    let tokenMatches = expectedBytes.length === suppliedBytes.length;
    if (tokenMatches) {
      let diff = 0;
      for (let i = 0; i < expectedBytes.length; i++) diff |= expectedBytes[i] ^ suppliedBytes[i];
      tokenMatches = diff === 0;
    }
    if (!tokenMatches) return json(req, { success: false, error: "Unauthorized" }, 401);
    if (password.length < 10 || password.length > 128) {
      return json(req, { success: false, error: "Password must contain 10–128 characters" }, 400);
    }

    const { data: student, error: studentError } = await admin
      .from("student_profiles")
      .select("id, auth_user_id, must_change_password")
      .eq("legacy_id", legacyId)
      .eq("is_active", true)
      .maybeSingle();
    if (studentError) return json(req, { success: false, error: "Could not find student account" }, 500);
    if (!student) return json(req, { success: false, error: "Student account not found" }, 404);

    const email = await syntheticEmail(legacyId);
    let authUserId = student.auth_user_id as string | null;
    if (authUserId) {
      const { error } = await admin.auth.admin.updateUserById(authUserId, { email, password, email_confirm: true });
      if (error) return json(req, { success: false, error: "Could not update student password" }, 500);
    } else {
      const { data, error } = await admin.auth.admin.createUser({
        email,
        password,
        email_confirm: true,
        user_metadata: { account_type: "student" },
      });
      if (error || !data.user) {
        return json(req, { success: false, error: "Could not create student login" }, 500);
      }
      authUserId = data.user.id;
      const { error: linkError } = await admin
        .from("student_profiles")
        .update({ auth_user_id: authUserId })
        .eq("id", student.id);
      if (linkError) {
        await admin.auth.admin.deleteUser(authUserId);
        return json(req, { success: false, error: "Could not link student login" }, 500);
      }
    }
    await admin.from("student_profiles").update({ must_change_password: true }).eq("id", student.id);
    return json(req, { success: true, message: "Student password has been set" });
  }

  if (action === "change_password") {
    const bearer = (req.headers.get("authorization") || "").replace(/^Bearer\\s+/i, "").trim();
    if (!bearer) return json(req, { success: false, error: "Authentication required" }, 401);
    if (password.length < 10 || password.length > 128) {
      return json(req, { success: false, error: "Password must contain 10–128 characters" }, 400);
    }
    const { data: authData, error: authError } = await admin.auth.getUser(bearer);
    if (authError || !authData.user) return json(req, { success: false, error: "Session expired" }, 401);
    const { data: profile, error: profileError } = await admin.from("student_profiles")
      .select("id").eq("auth_user_id", authData.user.id).eq("is_active", true).maybeSingle();
    if (profileError || !profile) return json(req, { success: false, error: "Student profile not found" }, 403);
    const { error: updateError } = await admin.auth.admin.updateUserById(authData.user.id, { password });
    if (updateError) return json(req, { success: false, error: "Could not update password" }, 500);
    const { error: flagError } = await admin.from("student_profiles")
      .update({ must_change_password: false }).eq("id", profile.id);
    if (flagError) return json(req, { success: false, error: "Password updated, but account status could not be saved" }, 500);
    return json(req, { success: true });
  }

  if (action !== "login") return json(req, { success: false, error: "Unknown action" }, 400);

  const clientIp = req.headers.get("cf-connecting-ip") || req.headers.get("x-forwarded-for")?.split(",")[0]?.trim() || "unknown";
  const rateKeyInput = `${clientIp}|student-login|${legacyId.toLowerCase()}`;
  const rateDigest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(rateKeyInput));
  const rateKeyHash = Array.from(new Uint8Array(rateDigest), (b) => b.toString(16).padStart(2, "0")).join("");
  const { data: allowedAttempt, error: rateLimitError } = await admin.rpc("consume_student_auth_attempt", { p_key_hash: rateKeyHash });
  if (rateLimitError) return json(req, { success: false, error: "Authentication temporarily unavailable" }, 503);
  if (allowedAttempt !== true) return json(req, { success: false, error: "Too many attempts. Try again in 15 minutes." }, 429);

  if (password.length < 1 || password.length > 128) {
    return json(req, { success: false, error: "Incorrect ID or password" }, 401);
  }

  const { data: student, error: studentError } = await admin
    .from("student_profiles")
    .select("id, auth_user_id, display_name, must_change_password")
    .eq("legacy_id", legacyId)
    .eq("is_active", true)
    .maybeSingle();

  // Keep account lookup failures indistinguishable from incorrect credentials.
  if (studentError || !student?.auth_user_id) {
    return json(req, { success: false, error: "Incorrect ID or password" }, 401);
  }

  const auth = createClient(supabaseUrl, anonKey, {
    auth: { autoRefreshToken: false, persistSession: false },
  });
  const email = await syntheticEmail(legacyId);
  const { data: signIn, error: signInError } = await auth.auth.signInWithPassword({ email, password });
  if (signInError || !signIn.session || signIn.user.id !== student.auth_user_id) {
    return json(req, { success: false, error: "Incorrect ID or password" }, 401);
  }

  return json(req, {
    success: true,
    access_token: signIn.session.access_token,
    refresh_token: signIn.session.refresh_token,
    expires_at: signIn.session.expires_at,
    user: { id: student.id, username: student.display_name },
    must_change_password: student.must_change_password === true,
  });
});
