import assert from "node:assert/strict";
import test from "node:test";
import { openCodeAttachmentParts } from "../src/openCodeChat.mjs";

test("encodes clipboard images and text files as OpenCode file parts", () => {
    const parts = openCodeAttachmentParts([
        { kind: "image", mime: "image/png", name: "pasted.png", data: "AQID" },
        { kind: "text", name: "notas.txt", data: "Descrição" },
    ], { supportsImage: true });

    assert.deepEqual(parts, [
        { type: "file", mime: "image/png", filename: "pasted.png", url: "data:image/png;base64,AQID" },
        { type: "file", mime: "text/plain", filename: "notas.txt", url: `data:text/plain;base64,${Buffer.from("Descrição").toString("base64")}` },
    ]);
});

test("reports unsupported attachments instead of silently sending without them", () => {
    assert.throws(() => openCodeAttachmentParts([
        { kind: "image", mime: "image/png", data: "AQID" },
    ], { supportsImage: false }), /não aceita imagens/);
});
