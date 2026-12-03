import "dotenv/config";
import { PrismaMariaDb } from "@prisma/adapter-mariadb";
import { PrismaClient } from "@prisma/client";

function databaseOptions() {
  const raw = process.env.DATABASE_URL;
  if (!raw) throw new Error("DATABASE_URL is required");
  const url = new URL(raw);
  if (url.protocol !== "mysql:") throw new Error("DATABASE_URL must use mysql:// for Beget MySQL");
  const database = decodeURIComponent(url.pathname.replace(/^\/+/, ""));
  if (!url.hostname || !url.username || !database) throw new Error("DATABASE_URL must include host, username and database name");
  return {
    host: url.hostname,
    port: Number(url.port || 3306),
    user: decodeURIComponent(url.username),
    password: decodeURIComponent(url.password),
    database,
    connectionLimit: Math.max(1, Math.min(5, Number(process.env.DB_CONNECTION_LIMIT || 3))),
    connectTimeout: 5000,
    acquireTimeout: 10000,
    idleTimeout: 60
  };
}

const adapter = new PrismaMariaDb(databaseOptions());
export const prisma = new PrismaClient({ adapter });
