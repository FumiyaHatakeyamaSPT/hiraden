import assert from "node:assert/strict";
import test from "node:test";
import { setDialogContent } from "../../public/dialog.js";

function dialogStub() {
    return {
        labels: {},
        setAttribute(name, value) { this.labels[name] = value; },
    };
}

test("confirmation and PDF dialogs have distinct accessible headings", () => {
    const confirmation = dialogStub();
    const pdf = dialogStub();
    setDialogContent(confirmation, "共有を変更", "<button>決定</button>", { form: true });
    setDialogContent(pdf, "未登録の変更があります", "<details></details>");

    const confirmId = confirmation.labels["aria-labelledby"];
    const pdfId = pdf.labels["aria-labelledby"];
    assert.notEqual(confirmId, pdfId);
    assert.ok(confirmation.innerHTML.startsWith(`<form><h2 id="${confirmId}">共有を変更</h2>`));
    assert.ok(pdf.innerHTML.startsWith(`<h2 id="${pdfId}">未登録の変更があります</h2>`));
});

test("reused dialog refreshes its label and renders title as text", () => {
    const dialog = dialogStub();
    setDialogContent(dialog, "確認", "");
    const priorId = dialog.labels["aria-labelledby"];
    setDialogContent(dialog, "<未登録> & 確認", "<button>閉じる</button>", { message: true });

    const id = dialog.labels["aria-labelledby"];
    assert.notEqual(id, priorId);
    assert.equal(dialog.innerHTML, `<p id="${id}">&lt;未登録&gt; &amp; 確認</p><button>閉じる</button>`);
});
