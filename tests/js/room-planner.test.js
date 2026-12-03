import assert from "node:assert/strict";
import test from "node:test";
import { roomPlanner } from "../../resources/js/room-planner.js";

test("room planner distinguishes estimated and recorded dimensions", () => {
  const planner = roomPlanner();
  planner.result = { layout: { width: 12, depth: 10 } };

  planner.$root = { dataset: { approximateGeometry: "1" } };
  assert.equal(planner.dimensions(), "12 m × 10 m · ukuran awal");

  planner.$root.dataset.approximateGeometry = "0";
  assert.equal(planner.dimensions(), "12 m × 10 m · ukuran tercatat");
});
