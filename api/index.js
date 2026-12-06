"use strict";

const crypto = require("node:crypto");
const fs = require("node:fs/promises");
const { promisify } = require("node:util");
const { Pool } = require("pg");
const formidablePackage = require("formidable");
const sharp = require("sharp");

const createForm = formidablePackage.formidable || formidablePackage.default || formidablePackage;
const scrypt = promisify(crypto.scrypt);
const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
const MAX_IMAGE_PIXELS = 20_000_000;
const ORDER_STATUSES = ["Menunggu konfirmasi", "Diproses", "Dikirim", "Selesai", "Dibatalkan"];
const DEFAULT_PRODUCTS = [
  ["Bakso Aci", "Bakso aci dengan kuah gurih dan cita rasa pedas yang nikmat.", 12000, "🍲"],
  ["Cireng Kuah Keju", "Cireng kenyal dengan kuah keju creamy dan gurih.", 15000, "🧀"],
];

let pool;
let schemaPromise;

class ApiError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

function sendJson(res, status, payload) {
  res.statusCode = status;
  res.setHeader("Content-Type", "application/json; charset=utf-8");
  res.setHeader("Cache-Control", "no-store, private");
  res.end(JSON.stringify(payload));
}

function configuredPool() {
  const connectionString = process.env.DATABASE_URL || process.env.POSTGRES_URL;
  if (!connectionString) {
    throw new ApiError(503, "Database belum dikonfigurasi. Tambahkan DATABASE_URL pada Environment Variables Vercel.");
  }
  if (!process.env.SESSION_SECRET || process.env.SESSION_SECRET.length < 32) {
    throw new ApiError(503, "SESSION_SECRET belum dikonfigurasi atau terlalu pendek (minimal 32 karakter).");
  }
  if (!pool) {
    pool = new Pool({ connectionString, max: 1, idleTimeoutMillis: 10000, connectionTimeoutMillis: 5000 });
  }
  return pool;
}

async function ensureSchema(db) {
  if (!schemaPromise) {
    schemaPromise = (async () => {
      await db.query(`CREATE TABLE IF NOT EXISTS admins (
        id BIGSERIAL PRIMARY KEY,
        username TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
      )`);
      await db.query(`CREATE TABLE IF NOT EXISTS products (
        id BIGSERIAL PRIMARY KEY,
        name TEXT NOT NULL,
        description TEXT NOT NULL DEFAULT '',
        price INTEGER NOT NULL CHECK (price > 0),
        emoji TEXT NOT NULL DEFAULT '🍽️',
        active BOOLEAN NOT NULL DEFAULT TRUE,
        created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
        updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
      )`);
      await db.query(`CREATE TABLE IF NOT EXISTS product_images (
        product_id BIGINT PRIMARY KEY REFERENCES products(id) ON DELETE CASCADE,
        mime_type TEXT NOT NULL CHECK (mime_type = 'image/jpeg'),
        image_data BYTEA NOT NULL,
        updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
      )`);
      await db.query(`CREATE TABLE IF NOT EXISTS orders (
        id TEXT PRIMARY KEY,
        customer_name TEXT NOT NULL,
        phone TEXT NOT NULL,
        address TEXT NOT NULL,
        delivery TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        payment TEXT NOT NULL,
        items_json JSONB NOT NULL,
        total BIGINT NOT NULL CHECK (total >= 0),
        status TEXT NOT NULL,
        access_hash TEXT NOT NULL,
        ip_hash TEXT NOT NULL,
        created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
        updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
      )`);
      await db.query("CREATE INDEX IF NOT EXISTS idx_orders_created_at ON orders(created_at)");
      await db.query("CREATE INDEX IF NOT EXISTS idx_orders_ip_created ON orders(ip_hash, created_at)");
      await db.query(`CREATE TABLE IF NOT EXISTS login_attempts (
        ip_hash TEXT PRIMARY KEY,
        attempts INTEGER NOT NULL,
        window_started BIGINT NOT NULL,
        blocked_until BIGINT NOT NULL DEFAULT 0
      )`);
    })();
  }
  try {
    await schemaPromise;
  } catch (error) {
    schemaPromise = null;
    throw error;
  }
}

function secureEqual(left, right) {
  if (typeof left !== "string" || typeof right !== "string") return false;
  const leftBuffer = Buffer.from(left);
  const rightBuffer = Buffer.from(right);
  if (leftBuffer.length !== rightBuffer.length) return false;
  return crypto.timingSafeEqual(leftBuffer, rightBuffer);
}

function sessionSecret() {
  return process.env.SESSION_SECRET;
}

function signSession(session) {
  const payload = Buffer.from(JSON.stringify(session)).toString("base64url");
  const signature = crypto.createHmac("sha256", sessionSecret()).update(payload).digest("base64url");
  return `${payload}.${signature}`;
}

function parseSessionToken(token) {
  if (typeof token !== "string") return null;
  const [payload, signature, extra] = token.split(".");
  if (!payload || !signature || extra !== undefined) return null;
  const expected = crypto.createHmac("sha256", sessionSecret()).update(payload).digest("base64url");
  if (!secureEqual(signature, expected)) return null;
  try {
    const session = JSON.parse(Buffer.from(payload, "base64url").toString("utf8"));
    if (!session || !Number.isInteger(session.exp) || session.exp <= Date.now()) return null;
    return session;
  } catch {
    return null;
  }
}

function writeSession(res, session) {
  const value = signSession(session);
  const secure = process.env.VERCEL || process.env.NODE_ENV === "production" ? "; Secure" : "";
  res.setHeader("Set-Cookie", `sara_session=${value}; Path=/; HttpOnly; SameSite=Strict; Max-Age=28800${secure}`);
}

function createSession(res, admin = null) {
  const session = {
    csrf: crypto.randomBytes(32).toString("hex"),
    exp: Date.now() + 8 * 60 * 60 * 1000,
  };
  if (admin) {
    session.adminId = Number(admin.id);
    session.authHash = crypto.createHash("sha256").update(admin.password_hash).digest("hex");
  }
  writeSession(res, session);
  return session;
}

function getSession(req, res) {
  const cookies = String(req.headers.cookie || "").split(";");
  const cookie = cookies.map((part) => part.trim()).find((part) => part.startsWith("sara_session="));
  const session = cookie ? parseSessionToken(cookie.slice("sara_session=".length)) : null;
  if (session && typeof session.csrf === "string") return session;
  return createSession(res);
}

function requireCsrf(req, session) {
  if (!secureEqual(String(req.headers["x-csrf-token"] || ""), session.csrf)) {
    throw new ApiError(419, "Sesi keamanan tidak valid. Muat ulang halaman lalu coba lagi.");
  }
}

async function currentAdmin(db, session) {
  if (!Number.isSafeInteger(session.adminId) || typeof session.authHash !== "string") return null;
  const result = await db.query("SELECT id, username, password_hash FROM admins WHERE id = $1", [session.adminId]);
  const admin = result.rows[0];
  if (!admin) return null;
  const currentHash = crypto.createHash("sha256").update(admin.password_hash).digest("hex");
  return secureEqual(currentHash, session.authHash) ? admin : null;
}

async function requireAdmin(db, session) {
  const admin = await currentAdmin(db, session);
  if (!admin) throw new ApiError(401, "Silakan login kembali sebagai admin.");
  return admin;
}

function textLength(value) {
  return Array.from(value).length;
}

async function readJson(req) {
  if (req.body && typeof req.body === "object" && !Buffer.isBuffer(req.body)) return req.body;
  if (typeof req.body === "string") {
    try {
      return JSON.parse(req.body);
    } catch {
      throw new ApiError(400, "Format permintaan tidak valid.");
    }
  }
  const chunks = [];
  let size = 0;
  for await (const chunk of req) {
    size += chunk.length;
    if (size > 65536) throw new ApiError(413, "Permintaan terlalu besar.");
    chunks.push(chunk);
  }
  try {
    return JSON.parse(Buffer.concat(chunks).toString("utf8"));
  } catch {
    throw new ApiError(400, "Format permintaan tidak valid.");
  }
}

function hashClientIp(req) {
  const forwarded = String(req.headers["x-forwarded-for"] || "");
  const ip = forwarded.split(",").map((part) => part.trim()).filter(Boolean).pop() || "unknown";
  return crypto.createHash("sha256").update(ip).digest("hex");
}

async function hashPassword(password) {
  const salt = crypto.randomBytes(16);
  const hash = await scrypt(password, salt, 64);
  return `scrypt$${salt.toString("hex")}$${hash.toString("hex")}`;
}

async function verifyPassword(password, stored) {
  const parts = String(stored || "").split("$");
  if (parts.length !== 3 || parts[0] !== "scrypt" || !/^[a-f0-9]{32}$/.test(parts[1]) || !/^[a-f0-9]{128}$/.test(parts[2])) {
    return false;
  }
  const actual = await scrypt(password, Buffer.from(parts[1], "hex"), 64);
  return crypto.timingSafeEqual(actual, Buffer.from(parts[2], "hex"));
}

function productFields(row) {
  return {
    id: Number(row.id),
    name: row.name,
    description: row.description,
    price: Number(row.price),
    emoji: row.emoji,
    image: Boolean(row.image_available),
    active: Boolean(row.active),
  };
}

async function getProducts(db, activeOnly) {
  const where = activeOnly ? "WHERE p.active = TRUE" : "";
  const result = await db.query(
    `SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available
     FROM products p ${where} ORDER BY p.id DESC`
  );
  return result.rows.map(productFields);
}

async function getOrderForCustomer(db, id, token) {
  if (!/^PO[0-9]{6}-[A-F0-9]{6}$/.test(id) || !/^[a-f0-9]{64}$/.test(token)) {
    throw new ApiError(404, "Pesanan tidak ditemukan.");
  }
  const result = await db.query("SELECT * FROM orders WHERE id = $1", [id]);
  const order = result.rows[0];
  const providedHash = crypto.createHash("sha256").update(token).digest("hex");
  if (!order || !secureEqual(order.access_hash, providedHash)) {
    throw new ApiError(404, "Pesanan tidak ditemukan.");
  }
  return {
    id: order.id,
    name: order.customer_name,
    phone: order.phone,
    address: order.address,
    delivery: order.delivery,
    note: order.note,
    payment: order.payment,
    items: order.items_json,
    total: Number(order.total),
    status: order.status,
    created_at: order.created_at,
  };
}

function setupKeyReady() {
  return typeof process.env.ADMIN_SETUP_KEY === "string" && process.env.ADMIN_SETUP_KEY.length >= 32;
}

async function parseImageUpload(req) {
  const form = createForm({
    maxFileSize: MAX_IMAGE_BYTES,
    maxTotalFileSize: MAX_IMAGE_BYTES + 65536,
    maxFields: 5,
    maxFieldsSize: 8192,
    allowEmptyFiles: false,
    multiples: false,
  });
  try {
    return await form.parse(req);
  } catch (error) {
    if (error.httpCode === 413 || error.code === 1009 || error.code === "LIMIT_FILE_SIZE") {
      throw new ApiError(413, "Ukuran gambar maksimal 2 MB.");
    }
    throw new ApiError(422, "Gambar gagal diunggah. Periksa file lalu coba lagi.");
  }
}

async function normalizedImage(file) {
  if (!file) throw new ApiError(422, "Pilih gambar untuk diunggah.");
  if (!file.filepath || Number(file.size) < 1 || Number(file.size) > MAX_IMAGE_BYTES) {
    throw new ApiError(413, "Ukuran gambar maksimal 2 MB.");
  }
  const original = await fs.readFile(file.filepath);
  try {
    const input = sharp(original, { limitInputPixels: MAX_IMAGE_PIXELS, failOn: "error" });
    const metadata = await input.metadata();
    if (!["jpeg", "png", "webp"].includes(metadata.format) ||
        !metadata.width || !metadata.height || metadata.width > 6000 ||
        metadata.height > 6000 || metadata.width * metadata.height > MAX_IMAGE_PIXELS) {
      throw new ApiError(422, "Format/resolusi gambar tidak valid. Gunakan JPEG, PNG, atau WebP hingga 20 MP.");
    }
    const output = await sharp(original, { limitInputPixels: MAX_IMAGE_PIXELS, failOn: "error" })
      .rotate()
      .jpeg({ quality: 85 })
      .toBuffer();
    if (output.length > MAX_IMAGE_BYTES) throw new ApiError(413, "Gambar hasil pemrosesan terlalu besar.");
    return output;
  } catch (error) {
    if (error instanceof ApiError) throw error;
    throw new ApiError(422, "File bukan gambar yang valid atau tidak dapat diproses.");
  } finally {
    await fs.unlink(file.filepath).catch((error) => {
      if (error.code !== "ENOENT") console.error("Temporary image cleanup failed.");
    });
  }
}

async function handleSetup(db, req, res, session) {
  requireCsrf(req, session);
  if (!setupKeyReady()) {
    throw new ApiError(503, "ADMIN_SETUP_KEY belum dikonfigurasi dengan secret minimal 32 karakter.");
  }
  const body = await readJson(req);
  if (!secureEqual(String(body.setup_key || ""), process.env.ADMIN_SETUP_KEY)) {
    throw new ApiError(403, "Kunci setup tidak valid.");
  }
  const username = String(body.username || "").trim().toLowerCase();
  const password = String(body.password || "");
  if (!/^[a-z0-9._-]{3,50}$/.test(username)) throw new ApiError(422, "Username harus 3-50 karakter (huruf, angka, titik, garis bawah, atau tanda hubung).");
  if (textLength(password) < 6 || Buffer.byteLength(password, "utf8") > 1024) {
    throw new ApiError(422, "Password admin minimal 6 karakter.");
  }

  const client = await db.connect();
  let inTransaction = false;
  try {
    await client.query("BEGIN");
    inTransaction = true;
    await client.query("SELECT pg_advisory_xact_lock(735024180)");
    const existing = await client.query("SELECT COUNT(*)::int AS count FROM admins");
    if (existing.rows[0].count > 0) throw new ApiError(409, "Admin sudah dibuat. Setup pertama hanya dapat digunakan sekali.");
    const passwordHash = await hashPassword(password);
    const admin = await client.query(
      "INSERT INTO admins (username, password_hash) VALUES ($1, $2) RETURNING id, username, password_hash",
      [username, passwordHash]
    );
    for (const product of DEFAULT_PRODUCTS) {
      await client.query("INSERT INTO products (name, description, price, emoji) VALUES ($1, $2, $3, $4)", product);
    }
    await client.query("COMMIT");
    inTransaction = false;
    const newSession = createSession(res, admin.rows[0]);
    sendJson(res, 201, { ok: true, csrf: newSession.csrf });
  } catch (error) {
    if (inTransaction) await client.query("ROLLBACK");
    throw error;
  } finally {
    client.release();
  }
}

async function handleLogin(db, req, res, session) {
  requireCsrf(req, session);
  const body = await readJson(req);
  const username = String(body.username || "").trim().toLowerCase();
  const password = String(body.password || "");
  if (!username || !password || textLength(username) > 50 || Buffer.byteLength(password, "utf8") > 1024) {
    throw new ApiError(401, "Username atau password salah.");
  }

  const ipHash = hashClientIp(req);
  const now = Math.floor(Date.now() / 1000);
  const rateResult = await db.query("SELECT attempts, window_started, blocked_until FROM login_attempts WHERE ip_hash = $1", [ipHash]);
  const rate = rateResult.rows[0];
  if (rate && Number(rate.blocked_until) > now) {
    throw new ApiError(429, "Terlalu banyak percobaan. Coba lagi dalam beberapa menit.");
  }

  const result = await db.query("SELECT id, username, password_hash FROM admins WHERE username = $1", [username]);
  const admin = result.rows[0];
  const valid = admin ? await verifyPassword(password, admin.password_hash) : false;
  if (!valid) {
    let windowStarted = rate ? Number(rate.window_started) : now;
    let attempts = rate ? Number(rate.attempts) : 0;
    if (now - windowStarted >= 900) {
      windowStarted = now;
      attempts = 0;
    }
    attempts += 1;
    const blockedUntil = attempts >= 5 ? now + 900 : 0;
    await db.query(
      `INSERT INTO login_attempts (ip_hash, attempts, window_started, blocked_until)
       VALUES ($1, $2, $3, $4)
       ON CONFLICT (ip_hash) DO UPDATE SET attempts = EXCLUDED.attempts,
         window_started = EXCLUDED.window_started, blocked_until = EXCLUDED.blocked_until`,
      [ipHash, attempts, windowStarted, blockedUntil]
    );
    throw new ApiError(401, "Username atau password salah.");
  }

  await db.query("DELETE FROM login_attempts WHERE ip_hash = $1", [ipHash]);
  const newSession = createSession(res, admin);
  sendJson(res, 200, { ok: true, csrf: newSession.csrf });
}

async function handleOrderCreate(db, req, res, session) {
  requireCsrf(req, session);
  const body = await readJson(req);
  const name = String(body.name || "").trim();
  const phone = String(body.phone || "").replace(/[\s().-]/g, "");
  const address = String(body.address || "").trim();
  const delivery = String(body.delivery || "");
  const note = String(body.note || "").trim();
  const payment = String(body.payment || "");
  if (!name || textLength(name) > 100 || !/^\+?[0-9]{8,18}$/.test(phone) ||
      !address || textLength(address) > 1000 || textLength(note) > 500) {
    throw new ApiError(422, "Periksa kembali nama, nomor WhatsApp, alamat, dan catatan.");
  }
  if (!["Antar", "Ambil sendiri"].includes(delivery) ||
      !["Transfer / QRIS (konfirmasi admin)", "Bayar saat menerima pesanan (konfirmasi admin)"].includes(payment)) {
    throw new ApiError(422, "Metode pengantaran atau pembayaran tidak valid.");
  }
  if (!Array.isArray(body.items) || body.items.length < 1 || body.items.length > 30) {
    throw new ApiError(422, "Keranjang kosong atau jumlah jenis produk tidak valid.");
  }

  const quantities = new Map();
  for (const item of body.items) {
    const productId = Number(item?.product_id);
    const quantity = Number(item?.quantity);
    if (!Number.isSafeInteger(productId) || productId < 1 || !Number.isSafeInteger(quantity) || quantity < 1 || quantity > 99) {
      throw new ApiError(422, "Jumlah produk tidak valid.");
    }
    const sum = (quantities.get(productId) || 0) + quantity;
    if (sum > 99) throw new ApiError(422, "Jumlah produk melebihi batas.");
    quantities.set(productId, sum);
  }

  const ipHash = hashClientIp(req);
  const recentOrders = await db.query(
    "SELECT COUNT(*)::int AS count FROM orders WHERE ip_hash = $1 AND created_at >= NOW() - INTERVAL '1 hour'",
    [ipHash]
  );
  if (recentOrders.rows[0].count >= 10) throw new ApiError(429, "Batas pemesanan tercapai. Hubungi admin melalui WhatsApp.");

  const ids = [...quantities.keys()];
  const products = await db.query("SELECT id, name, price FROM products WHERE active = TRUE AND id = ANY($1::bigint[])", [ids]);
  if (products.rows.length !== ids.length) throw new ApiError(409, "Salah satu produk sudah tidak tersedia. Perbarui keranjang Anda.");
  const items = products.rows.map((product) => ({
    product_id: Number(product.id),
    name: product.name,
    price: Number(product.price),
    qty: quantities.get(Number(product.id)),
  }));
  const total = items.reduce((sum, item) => sum + item.price * item.qty, 0);
  const id = `PO${new Date().toISOString().slice(2, 10).replace(/-/g, "")}-${crypto.randomBytes(3).toString("hex").toUpperCase()}`;
  const token = crypto.randomBytes(32).toString("hex");
  const created = await db.query(
    `INSERT INTO orders
      (id, customer_name, phone, address, delivery, note, payment, items_json, total, status, access_hash, ip_hash)
     VALUES ($1, $2, $3, $4, $5, $6, $7, $8::jsonb, $9, $10, $11, $12)
     RETURNING created_at`,
    [id, name, phone, address, delivery, note, payment, JSON.stringify(items), total, ORDER_STATUSES[0],
      crypto.createHash("sha256").update(token).digest("hex"), ipHash]
  );
  sendJson(res, 201, {
    order: { id, token, name, phone, address, delivery, note, payment, items, total, status: ORDER_STATUSES[0], created_at: created.rows[0].created_at },
  });
}

async function handleImageUpload(db, req, res, session) {
  requireCsrf(req, session);
  await requireAdmin(db, session);
  const [fields, files] = await parseImageUpload(req);
  const rawId = Array.isArray(fields.product_id) ? fields.product_id[0] : fields.product_id;
  const productId = Number(rawId);
  const file = Array.isArray(files.image) ? files.image[0] : files.image;
  let image;
  try {
    if (!Number.isSafeInteger(productId) || productId < 1) {
      throw new ApiError(422, "Produk tidak valid. Simpan produk terlebih dahulu.");
    }
    const exists = await db.query("SELECT 1 FROM products WHERE id = $1", [productId]);
    if (!exists.rowCount) {
      throw new ApiError(404, "Produk tidak ditemukan. Simpan produk terlebih dahulu.");
    }
    image = await normalizedImage(file);
    await db.query(
      `INSERT INTO product_images (product_id, mime_type, image_data)
       VALUES ($1, 'image/jpeg', $2)
       ON CONFLICT (product_id) DO UPDATE SET mime_type = EXCLUDED.mime_type,
         image_data = EXCLUDED.image_data, updated_at = NOW()`,
      [productId, image]
    );
    sendJson(res, 200, { ok: true });
  } finally {
    if (file?.filepath) {
      await fs.unlink(file.filepath).catch((error) => {
        if (error.code !== "ENOENT") console.error("Temporary image cleanup failed.");
      });
    }
  }
}

async function handleAdminData(db, res, session) {
  await requireAdmin(db, session);
  const products = await getProducts(db, false);
  const result = await db.query(
    `SELECT id, customer_name AS name, phone, address, delivery, note, payment,
       items_json AS items, total, status, created_at
     FROM orders ORDER BY created_at DESC LIMIT 500`
  );
  const orders = result.rows.map((order) => ({ ...order, total: Number(order.total) }));
  const reportResult = await db.query(
    `SELECT
       COUNT(*) FILTER (WHERE status <> 'Dibatalkan')::int AS valid_orders,
       COALESCE(SUM(total) FILTER (WHERE status <> 'Dibatalkan'), 0)::bigint AS order_value,
       COUNT(*) FILTER (WHERE status = 'Selesai')::int AS completed_orders,
       COALESCE(SUM(total) FILTER (WHERE status = 'Selesai'), 0)::bigint AS completed_value
     FROM orders`
  );
  const report = Object.fromEntries(Object.entries(reportResult.rows[0]).map(([key, value]) => [key, Number(value)]));
  sendJson(res, 200, { products, orders, statuses: ORDER_STATUSES, report });
}

async function handler(req, res) {
  res.setHeader("X-Content-Type-Options", "nosniff");
  res.setHeader("Referrer-Policy", "no-referrer");
  try {
    const db = configuredPool();
    await ensureSchema(db);
    const session = getSession(req, res);
    const action = String(req.query?.action || new URL(req.url, "http://localhost").searchParams.get("action") || "");
    const method = String(req.method || "GET").toUpperCase();

    if (method === "GET" && action === "bootstrap") {
      const [products, count, admin] = await Promise.all([
        getProducts(db, true),
        db.query("SELECT COUNT(*)::int AS count FROM admins"),
        currentAdmin(db, session),
      ]);
      return sendJson(res, 200, {
        csrf: session.csrf,
        admin_ready: count.rows[0].count > 0,
        setup_ready: setupKeyReady(),
        setup_mode: "web",
        authenticated: Boolean(admin),
        products,
      });
    }

    if (method === "GET" && action === "products") {
      return sendJson(res, 200, { products: await getProducts(db, true) });
    }

    if (method === "GET" && action === "product-image") {
      const id = Number(req.query?.id || new URL(req.url, "http://localhost").searchParams.get("id"));
      if (!Number.isSafeInteger(id) || id < 1) throw new ApiError(404, "Gambar tidak ditemukan.");
      const result = await db.query("SELECT mime_type, image_data FROM product_images WHERE product_id = $1", [id]);
      if (!result.rows[0]) throw new ApiError(404, "Gambar tidak ditemukan.");
      res.statusCode = 200;
      res.setHeader("Content-Type", result.rows[0].mime_type);
      res.setHeader("Cache-Control", "no-store, private");
      return res.end(result.rows[0].image_data);
    }

    if (method === "POST" && action === "setup") {
      return await handleSetup(db, req, res, session);
    }

    if (method === "POST" && action === "login") {
      return await handleLogin(db, req, res, session);
    }

    if (method === "POST" && action === "logout") {
      requireCsrf(req, session);
      await requireAdmin(db, session);
      const newSession = createSession(res);
      return sendJson(res, 200, { ok: true, csrf: newSession.csrf });
    }

    if (method === "POST" && action === "order-create") {
      return await handleOrderCreate(db, req, res, session);
    }

    if (method === "POST" && action === "order") {
      requireCsrf(req, session);
      const body = await readJson(req);
      const order = await getOrderForCustomer(db, String(body.id || ""), String(body.token || ""));
      return sendJson(res, 200, { order });
    }

    if (method === "GET" && action === "admin-data") {
      return await handleAdminData(db, res, session);
    }

    if (method === "POST" && action === "product-save") {
      requireCsrf(req, session);
      await requireAdmin(db, session);
      const body = await readJson(req);
      const id = body.id === null || body.id === undefined || body.id === "" ? null : Number(body.id);
      const name = String(body.name || "").trim();
      const description = String(body.description || "").trim();
      const emoji = String(body.emoji || "🍽️").trim();
      const price = Number(body.price);
      if ((id !== null && (!Number.isSafeInteger(id) || id < 1)) || !name || textLength(name) > 100 ||
          textLength(description) > 1000 || !Number.isSafeInteger(price) || price < 1 || price > 100000000 ||
          !emoji || textLength(emoji) > 8) {
        throw new ApiError(422, "Periksa kembali nama, deskripsi, harga, dan ikon produk.");
      }
      if (id === null) {
        const result = await db.query(
          "INSERT INTO products (name, description, price, emoji) VALUES ($1, $2, $3, $4) RETURNING id",
          [name, description, price, emoji]
        );
        return sendJson(res, 200, { ok: true, id: Number(result.rows[0].id) });
      }
      const result = await db.query(
        "UPDATE products SET name = $1, description = $2, price = $3, emoji = $4, updated_at = NOW() WHERE id = $5 RETURNING id",
        [name, description, price, emoji, id]
      );
      if (!result.rowCount) throw new ApiError(404, "Produk tidak ditemukan.");
      return sendJson(res, 200, { ok: true, id: Number(result.rows[0].id) });
    }

    if (method === "POST" && action === "product-image-upload") {
      return await handleImageUpload(db, req, res, session);
    }

    if (method === "POST" && action === "product-toggle") {
      requireCsrf(req, session);
      await requireAdmin(db, session);
      const body = await readJson(req);
      const id = Number(body.id);
      if (!Number.isSafeInteger(id) || id < 1 || ![0, 1, false, true].includes(body.active)) {
        throw new ApiError(422, "Data produk tidak valid.");
      }
      const active = body.active === 1 || body.active === true;
      const result = await db.query("UPDATE products SET active = $1, updated_at = NOW() WHERE id = $2 RETURNING id", [active, id]);
      if (!result.rowCount) throw new ApiError(404, "Produk tidak ditemukan.");
      return sendJson(res, 200, { ok: true });
    }

    if (method === "POST" && action === "order-status") {
      requireCsrf(req, session);
      await requireAdmin(db, session);
      const body = await readJson(req);
      const id = String(body.id || "");
      const status = String(body.status || "");
      if (!/^PO[0-9]{6}-[A-F0-9]{6}$/.test(id) || !ORDER_STATUSES.includes(status)) {
        throw new ApiError(422, "Status atau ID pesanan tidak valid.");
      }
      const result = await db.query("UPDATE orders SET status = $1, updated_at = NOW() WHERE id = $2 RETURNING id", [status, id]);
      if (!result.rowCount) throw new ApiError(404, "Pesanan tidak ditemukan.");
      return sendJson(res, 200, { ok: true });
    }

    throw new ApiError(404, "Endpoint tidak ditemukan.");
  } catch (error) {
    if (error instanceof ApiError) return sendJson(res, error.status, { error: error.message });
    console.error("Store API request failed:", error?.message || "unknown error");
    return sendJson(res, 500, { error: "Backend gagal terhubung ke database. Periksa DATABASE_URL dan log Vercel Function." });
  }
}

module.exports = handler;
