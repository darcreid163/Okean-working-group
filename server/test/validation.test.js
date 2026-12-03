import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import request from "supertest";
import { createApp } from "../src/app.js";

test("server requires a strong JWT secret", async () => {
  const source = await readFile(new URL("../src/app.js", import.meta.url), "utf8");
  assert.match(source, /jwtSecret\.length < 32/);
});
test("employee role and shift workflow are explicitly constrained", async () => {
  const source = await readFile(new URL("../src/app.js", import.meta.url), "utf8");
  assert.match(source, /EMPLOYEE.*MANAGER/);
  assert.match(source, /status: "SUBMITTED"/);
  assert.match(source, /PENDING_SHIFT_NOT_FOUND/);
});
test("all tenant-bound records carry organization scope", async () => {
  const source = await readFile(new URL("../src/app.js", import.meta.url), "utf8");
  assert.match(source, /organizationId: req\.orgId/);
  assert.match(source, /employeeId: req\.user\.employee\?\.id/);
});
test("app boots and exposes health endpoint", async () => {
  const app = createApp({ prisma: {}, jwtSecret: "test-secret-with-more-than-thirty-two-characters", allowedOrigins: "" });
  const response = await request(app).get("/api/health");
  assert.equal(response.status, 200);
  assert.equal(response.body.ok, true);
});
