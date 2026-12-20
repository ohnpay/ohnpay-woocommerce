// assets/checkout.js against a small stand-in for the browser. Run: node --test tests/checkout.test.mjs
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { runInNewContext } from "node:vm";

const source = readFileSync(new URL("../assets/checkout.js", import.meta.url), "utf8");
const PAYMENT_URL = "https://checkout.ohnpay.com/p/txn_1";
const RETURN_URL = "https://shop.example/order-received";

/** Load the order's payment page. */
function load({ mode = "modal", sdk = "works" } = {}) {
  const page = { went: [], opened: [] };
  const frame = { hidden: true };
  const button = { hidden: true, addEventListener: (_, listener) => (button.click = listener) };
  const root = {
    dataset: { mode, paymentUrl: PAYMENT_URL, returnUrl: RETURN_URL, locale: "th" },
    querySelector: (selector) => (selector.endsWith("frame") ? frame : button),
  };
  const window = {
    location: { assign: (url) => page.went.push(url) },
    setTimeout: (work) => work(),
  };
  if (sdk !== "blocked") {
    window.OhnPay = () => ({
      checkout(options) {
        if (sdk === "throws") throw new Error("invalid_payment_url");
        page.opened.push(options);
      },
    });
  }

  runInNewContext(source, { window, document: { querySelector: () => root } });
  return { page, frame, button, checkout: page.opened[0] };
}

test("a modal opens by itself, and a paid one goes to the order", () => {
  const { page, checkout } = load();
  assert.equal(checkout.mode, "modal");
  assert.equal(checkout.paymentUrl, PAYMENT_URL);
  assert.equal(checkout.container, undefined);
  checkout.onStatus({ status: "PENDING" });
  checkout.onStatus({ status: "VERIFYING" });
  assert.deepEqual(page.went, []);
  checkout.onStatus({ status: "PAID" });
  assert.deepEqual(page.went, [RETURN_URL]);
});

test("inline opens in the page", () => {
  const { frame, checkout } = load({ mode: "inline" });
  assert.equal(checkout.container, frame);
  assert.equal(frame.hidden, false);
});

test("closing before paying brings the button, which opens it again", () => {
  const { page, button, checkout } = load();
  checkout.onStatus({ status: "PENDING" });
  checkout.onClose();
  assert.equal(button.hidden, false);
  button.click();
  assert.equal(page.opened.length, 2);
  assert.equal(button.hidden, true);
  assert.deepEqual(page.went, []);
});

test("closing after a slip was attached goes to the order", () => {
  const { page, checkout } = load();
  checkout.onStatus({ status: "REVIEW" });
  assert.deepEqual(page.went, []);
  checkout.onClose();
  assert.deepEqual(page.went, [RETURN_URL]);
});

test("whatever keeps it from opening sends the customer to OhnPay's page", () => {
  const refused = load();
  refused.checkout.onError({ code: "origin_not_allowed" });
  assert.deepEqual(refused.page.went, [PAYMENT_URL]);
  assert.deepEqual(load({ sdk: "blocked" }).page.went, [PAYMENT_URL]);
  assert.deepEqual(load({ sdk: "throws" }).page.went, [PAYMENT_URL]);
});
