import { PrismaClient } from "@prisma/client";
import bcrypt from "bcryptjs";
import { createApp } from "./app.js";

const prisma = new PrismaClient();
const secret = process.env.JWT_SECRET;
if (!secret || secret.length < 32) throw new Error("Set JWT_SECRET to a random value of at least 32 characters");

async function bootstrap() {
  const email = process.env.BOOTSTRAP_ADMIN_EMAIL?.trim().toLowerCase();
  const password = process.env.BOOTSTRAP_ADMIN_PASSWORD;
  if (!email || !password) {
    console.warn("Bootstrap admin not configured. Set BOOTSTRAP_ADMIN_EMAIL and BOOTSTRAP_ADMIN_PASSWORD before first production start.");
    return;
  }
  if (password.length < 14) throw new Error("BOOTSTRAP_ADMIN_PASSWORD must be at least 14 characters");
  const exists = await prisma.user.findFirst({ where: { email } });
  if (exists) return;
  const organization = await prisma.organization.create({ data: { name: process.env.ORGANIZATION_NAME || "Okean" } });
  await prisma.user.create({ data: { organizationId: organization.id, email, passwordHash: await bcrypt.hash(password, 12), role: "OWNER" } });
  console.log("Initial Okean owner account created. Remove bootstrap credentials from deployment environment after first successful start.");
}

await bootstrap();
const app = createApp({ prisma, jwtSecret: secret });
const port = Number(process.env.PORT || 8080);
app.listen(port, "0.0.0.0", () => console.log(`Okean Smena API listening on :${port}`));
process.on("SIGTERM", async () => { await prisma.$disconnect(); process.exit(0); });
process.on("SIGINT", async () => { await prisma.$disconnect(); process.exit(0); });