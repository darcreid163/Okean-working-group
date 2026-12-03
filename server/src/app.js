import express from "express";
import helmet from "helmet";
import cors from "cors";
import rateLimit from "express-rate-limit";
import bcrypt from "bcryptjs";
import jwt from "jsonwebtoken";
import { z } from "zod";
import { PrismaClient } from "@prisma/client";
import path from "node:path";
import { fileURLToPath } from "node:url";
import crypto from "node:crypto";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const emailSchema = z.string().trim().email().max(254).transform(v => v.toLowerCase());
const loginSchema = z.object({ email: emailSchema, password: z.string().min(1).max(200) });
const employeeSchema = z.object({
  fullName: z.string().trim().min(2).max(120),
  email: emailSchema,
  phone: z.string().trim().max(40).optional().nullable(),
  position: z.string().trim().max(100).optional().nullable(),
  hourlyRateCents: z.number().int().min(0).max(100000000).default(0),
  role: z.enum(["EMPLOYEE", "MANAGER"]).default("EMPLOYEE")
});
const shiftSchema = z.object({
  workDate: z.string().datetime(),
  startedAt: z.string().datetime().optional().nullable(),
  endedAt: z.string().datetime().optional().nullable(),
  breakMinutes: z.number().int().min(0).max(720).default(0),
  note: z.string().trim().max(1000).optional().nullable()
});
const decisionSchema = z.object({ decision: z.enum(["APPROVED", "REJECTED"]), comment: z.string().trim().max(500).optional() });

export function createApp({ prisma = new PrismaClient(), jwtSecret = process.env.JWT_SECRET, allowedOrigins = process.env.CORS_ORIGIN || "" } = {}) {
  if (!jwtSecret || jwtSecret.length < 32) throw new Error("JWT_SECRET must contain at least 32 characters");
  const app = express();
  app.disable("x-powered-by");
  app.set("trust proxy", Number(process.env.TRUST_PROXY || 0));
  app.use(helmet({ contentSecurityPolicy: { directives: { defaultSrc: ["'self'"], styleSrc: ["'self'", "'unsafe-inline'", "https://fonts.googleapis.com"], fontSrc: ["'self'", "https://fonts.gstatic.com"], scriptSrc: ["'self'"], imgSrc: ["'self'", "data:"] } } }));
  const origins = allowedOrigins.split(",").map(x => x.trim()).filter(Boolean);
  app.use(cors({ origin(origin, cb) { if (!origin || origins.includes(origin)) return cb(null, true); return cb(new Error("Origin is not allowed")); }, credentials: false }));
  app.use(express.json({ limit: "256kb" }));
  app.use("/api/auth", rateLimit({ windowMs: 15 * 60 * 1000, limit: 30, standardHeaders: "draft-8", legacyHeaders: false }));

  const sign = user => jwt.sign({ sub: user.id, org: user.organizationId, role: user.role }, jwtSecret, { expiresIn: "8h", issuer: "okean-smena", audience: "okean-smena-client" });
  const auth = async (req, res, next) => {
    try {
      const token = (req.headers.authorization || "").replace(/^Bearer\s+/i, "");
      if (!token) return res.status(401).json({ error: "AUTH_REQUIRED" });
      const claims = jwt.verify(token, jwtSecret, { issuer: "okean-smena", audience: "okean-smena-client" });
      const user = await prisma.user.findFirst({ where: { id: claims.sub, organizationId: claims.org, isActive: true }, include: { employee: true } });
      if (!user) return res.status(401).json({ error: "ACCOUNT_DISABLED" });
      req.user = user; req.orgId = user.organizationId; next();
    } catch { return res.status(401).json({ error: "INVALID_OR_EXPIRED_TOKEN" }); }
  };
  const roles = (...allowed) => (req, res, next) => allowed.includes(req.user.role) ? next() : res.status(403).json({ error: "FORBIDDEN" });
  const audit = (req, action, entityType, entityId, metadata = {}) => prisma.auditLog.create({ data: {
    organizationId: req.orgId, actorId: req.user?.id, action, entityType, entityId,
    metadata, ipAddress: req.ip
  }});
  const employeeScope = req.user.role === "EMPLOYEE" ? { id: req.user.employee?.id || "__none__" } : {};

  app.get("/api/health", (_req, res) => res.json({ ok: true, service: "okean-smena-api", version: "1.0.0" }));
  app.post("/api/auth/login", async (req, res) => {
    const parsed = loginSchema.safeParse(req.body);
    if (!parsed.success) return res.status(400).json({ error: "VALIDATION_ERROR", details: parsed.error.flatten() });
    const user = await prisma.user.findFirst({ where: { email: parsed.data.email, isActive: true }, include: { employee: true, organization: true } });
    if (!user || !(await bcrypt.compare(parsed.data.password, user.passwordHash))) return res.status(401).json({ error: "INVALID_CREDENTIALS" });
    await audit({ orgId: user.organizationId, user: user, ip: req.ip }, "auth.login", "User", user.id);
    return res.json({ accessToken: sign(user), expiresIn: 28800, user: { id: user.id, email: user.email, role: user.role, organization: user.organization.name, employee: user.employee ? { id: user.employee.id, fullName: user.employee.fullName } : null } });
  });

  app.use("/api", auth);
  app.get("/api/me", (req, res) => res.json({ id: req.user.id, email: req.user.email, role: req.user.role, organizationId: req.orgId, employee: req.user.employee }));
  app.get("/api/dashboard", roles("OWNER", "MANAGER"), async (req, res) => {
    const [employees, pending, approved, today] = await Promise.all([
      prisma.employee.count({ where: { organizationId: req.orgId, isActive: true } }),
      prisma.shift.count({ where: { organizationId: req.orgId, status: "SUBMITTED" } }),
      prisma.shift.aggregate({ where: { organizationId: req.orgId, status: "APPROVED", workDate: { gte: new Date(new Date().getFullYear(), new Date().getMonth(), 1) } }, _sum: { amountCents: true }, _count: true }),
      prisma.shift.count({ where: { organizationId: req.orgId, workDate: { gte: new Date(new Date().setHours(0,0,0,0)) } } })
    ]);
    res.json({ employees, pendingApprovals: pending, monthApprovedAmountCents: approved._sum.amountCents || 0, monthApprovedShifts: approved._count, todayShifts: today });
  });
  app.get("/api/employees", roles("OWNER", "MANAGER"), async (req, res) => {
    const employees = await prisma.employee.findMany({ where: { organizationId: req.orgId }, orderBy: [{ isActive: "desc" }, { fullName: "asc" }], include: { user: { select: { email: true, role: true, isActive: true } }, _count: { select: { shifts: true } } } });
    res.json(employees);
  });
  app.post("/api/employees", roles("OWNER", "MANAGER"), async (req, res) => {
    const parsed = employeeSchema.safeParse(req.body);
    if (!parsed.success) return res.status(400).json({ error: "VALIDATION_ERROR", details: parsed.error.flatten() });
    if (req.user.role === "MANAGER" && parsed.data.role !== "EMPLOYEE") return res.status(403).json({ error: "MANAGER_CANNOT_CREATE_MANAGERS" });
    const temporaryPassword = crypto.randomBytes(9).toString("base64url");
    const result = await prisma.$transaction(async tx => {
      const passwordHash = await bcrypt.hash(temporaryPassword, 12);
      const user = await tx.user.create({ data: { organizationId: req.orgId, email: parsed.data.email, passwordHash, role: parsed.data.role } });
      const employee = await tx.employee.create({ data: { organizationId: req.orgId, userId: user.id, fullName: parsed.data.fullName, phone: parsed.data.phone, position: parsed.data.position, hourlyRateCents: parsed.data.hourlyRateCents } });
      await tx.auditLog.create({ data: { organizationId: req.orgId, actorId: req.user.id, action: "employee.created", entityType: "Employee", entityId: employee.id, ipAddress: req.ip } });
      return employee;
    });
    res.status(201).json({ employee: result, temporaryPassword });
  });
  app.patch("/api/employees/:id", roles("OWNER", "MANAGER"), async (req, res) => {
    const parsed = employeeSchema.partial().omit({ email: true, role: true }).safeParse(req.body);
    if (!parsed.success) return res.status(400).json({ error: "VALIDATION_ERROR", details: parsed.error.flatten() });
    const exists = await prisma.employee.findFirst({ where: { id: req.params.id, organizationId: req.orgId } });
    if (!exists) return res.status(404).json({ error: "EMPLOYEE_NOT_FOUND" });
    const employee = await prisma.$transaction(async tx => {
      const updated = await tx.employee.update({ where: { id: exists.id }, data: parsed.data });
      if (typeof parsed.data.isActive === "boolean" && updated.userId) {
        await tx.user.update({ where: { id: updated.userId }, data: { isActive: parsed.data.isActive } });
      }
      return updated;
    });
    await audit(req, "employee.updated", "Employee", employee.id, Object.keys(parsed.data));
    res.json(employee);
  });
  app.get("/api/shifts", async (req, res) => {
    const where = { organizationId: req.orgId, ... (req.user.role === "EMPLOYEE" ? { employeeId: req.user.employee?.id || "__none__" } : {}) };
    if (req.query.status && ["DRAFT","SUBMITTED","APPROVED","REJECTED"].includes(String(req.query.status))) where.status = String(req.query.status);
    if (req.query.from || req.query.to) where.workDate = { ...(req.query.from ? { gte: new Date(String(req.query.from)) } : {}), ...(req.query.to ? { lte: new Date(String(req.query.to)) } : {}) };
    const shifts = await prisma.shift.findMany({ where, orderBy: { workDate: "desc" }, take: 500, include: { employee: { select: { id: true, fullName: true, position: true } } } });
    res.json(shifts);
  });
  app.post("/api/shifts", async (req, res) => {
    const parsed = shiftSchema.safeParse(req.body);
    if (!parsed.success) return res.status(400).json({ error: "VALIDATION_ERROR", details: parsed.error.flatten() });
    const employee = req.user.role === "EMPLOYEE" ? req.user.employee : await prisma.employee.findFirst({ where: { id: req.body.employeeId, organizationId: req.orgId } });
    if (!employee || employee.organizationId !== req.orgId) return res.status(400).json({ error: "EMPLOYEE_REQUIRED" });
    const start = parsed.data.startedAt ? new Date(parsed.data.startedAt) : null;
    const end = parsed.data.endedAt ? new Date(parsed.data.endedAt) : null;
    if (start && end && end <= start) return res.status(400).json({ error: "END_MUST_FOLLOW_START" });
    const elapsedMinutes = start && end ? Math.floor((end-start)/60000) : 0;
    if (elapsedMinutes > 1440 || parsed.data.breakMinutes > elapsedMinutes) return res.status(400).json({ error: "INVALID_SHIFT_DURATION_OR_BREAK" });
    const minutes = start && end ? elapsedMinutes - parsed.data.breakMinutes : 0;
    const amountCents = Math.round(minutes / 60 * employee.hourlyRateCents);
    const shift = await prisma.shift.create({ data: { organizationId: req.orgId, employeeId: employee.id, workDate: new Date(parsed.data.workDate), startedAt: start, endedAt: end, breakMinutes: parsed.data.breakMinutes, hourlyRateCents: employee.hourlyRateCents, amountCents, note: parsed.data.note, status: "DRAFT" }, include: { employee: { select: { id: true, fullName: true } } } });
    await audit(req, "shift.created", "Shift", shift.id);
    res.status(201).json(shift);
  });
  app.post("/api/shifts/:id/submit", async (req, res) => {
    const where = { id: req.params.id, organizationId: req.orgId, ...(req.user.role === "EMPLOYEE" ? { employeeId: req.user.employee?.id || "__none__" } : {}) };
    const shift = await prisma.shift.findFirst({ where });
    if (!shift) return res.status(404).json({ error: "SHIFT_NOT_FOUND" });
    if (!shift.startedAt || !shift.endedAt || shift.status === "APPROVED") return res.status(409).json({ error: "SHIFT_NOT_READY" });
    const updated = await prisma.shift.update({ where: { id: shift.id }, data: { status: "SUBMITTED", submittedAt: new Date(), reviewComment: null } });
    await audit(req, "shift.submitted", "Shift", shift.id);
    res.json(updated);
  });
  app.post("/api/shifts/:id/decision", roles("OWNER", "MANAGER"), async (req, res) => {
    const parsed = decisionSchema.safeParse(req.body);
    if (!parsed.success) return res.status(400).json({ error: "VALIDATION_ERROR", details: parsed.error.flatten() });
    const shift = await prisma.shift.findFirst({ where: { id: req.params.id, organizationId: req.orgId, status: "SUBMITTED" } });
    if (!shift) return res.status(404).json({ error: "PENDING_SHIFT_NOT_FOUND" });
    const updated = await prisma.shift.update({ where: { id: shift.id }, data: { status: parsed.data.decision, reviewedAt: new Date(), reviewedById: req.user.id, reviewComment: parsed.data.comment || null } });
    await audit(req, "shift."+parsed.data.decision.toLowerCase(), "Shift", shift.id, { comment: parsed.data.comment || null });
    res.json(updated);
  });
  app.get("/api/audit", roles("OWNER"), async (req, res) => {
    const logs = await prisma.auditLog.findMany({ where: { organizationId: req.orgId }, orderBy: { createdAt: "desc" }, take: 200, include: { actor: { select: { email: true, role: true } } } });
    res.json(logs);
  });

  app.use("/admin", express.static(path.resolve(__dirname, "../public"), { extensions: ["html"] }));
  app.get("/", (_req, res) => res.redirect("/admin/"));
  app.use((err, _req, res, _next) => {
    if (err?.code === "P2002") return res.status(409).json({ error: "DUPLICATE_EMAIL" });
    console.error(err);
    res.status(500).json({ error: "INTERNAL_SERVER_ERROR" });
  });
  return app;
}