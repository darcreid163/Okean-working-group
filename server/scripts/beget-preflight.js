import "dotenv/config";
import { prisma } from "../src/db.js";

const [nodeMajor, nodeMinor] = process.versions.node.split(".").map(Number);
if (nodeMajor < 22 || (nodeMajor === 22 && nodeMinor < 12)) {
  console.error(`Unsupported Node.js ${process.version}; use Node 24.15.0 on Beget Ubuntu 22.04.`);
  process.exit(1);
}

const required = ["DATABASE_URL", "JWT_SECRET"];
const missing = required.filter(key => !process.env[key]);
if (missing.length) {
  console.error(`Missing environment variables: ${missing.join(", ")}`);
  process.exitCode = 1;
} else {
  try {
    const rows = await prisma.$queryRaw`SELECT VERSION() AS version, DATABASE() AS databaseName`;
    const row = rows[0];
    console.log("Okean Workforce Beget preflight: OK");
    console.log(`Node.js: ${process.version}`);
    console.log(`Database: ${row.databaseName}`);
    console.log(`MySQL server: ${row.version}`);
    console.log(`Connection pool limit: ${process.env.DB_CONNECTION_LIMIT || "3 (default)"}`);
  } catch (error) {
    console.error("Database preflight failed:", error.message);
    process.exitCode = 1;
  }
}

await prisma.$disconnect();
