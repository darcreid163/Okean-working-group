import "dotenv/config";
import bcrypt from "bcryptjs";
import { createApp } from "./app.js";
import { prisma } from "./db.js";

const secret = process.env.JWT_SECRET;
if (!secret || secret.length < 32) throw new Error("Set JWT_SECRET to a random value of at least 32 characters");

async function bootstrap() {
  const email = process.env.BOOTSTRAP_ADMIN_EMAIL?.trim().toLowerCase();
  const password = process.env.BOOTSTRAP_ADMIN_PASSWORD;
  if (!email || !password) {
    console.warn("Bootstrap admin not configured. Existing installations can start without bootstrap credentials.");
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
const port = Number(process.env.PORT || 3000);
const server = app.listen(port, "0.0.0.0", () => console.log(`Okean Workforce listening on :${port}`));

async function shutdown() {
  server.close(async () => {
    await prisma.$disconnect();
    process.exit(0);
  });
  setTimeout(() => process.exit(1), 10000).unref();
}
process.on("SIGTERM", shutdown);
process.on("SIGINT", shutdown);
