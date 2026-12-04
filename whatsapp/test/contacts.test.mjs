// Contatos que o WhatsApp sincroniza (nomes salvos no celular) e o número
// que alguém dita: a busca e as formas de achar o chat certo.
import assert from "node:assert/strict";
import { test } from "node:test";
import { createContacts, phoneCandidates } from "../src/contacts.mjs";

function memoryStore(initial = []) {
    return { data: initial, load() { return this.data; }, save(list) { this.data = list; } };
}

test("junta o que chega em partes (nome salvo, nome do perfil, número) e guarda", () => {
    const store = memoryStore();
    const contacts = createContacts(store);
    contacts.upsert([{ id: "559391174309@s.whatsapp.net", notify: "Zé" }]);
    contacts.upsert([{ id: "559391174309@s.whatsapp.net", name: "José da Silva" }]);
    contacts.upsert([{ id: "123@lid", phoneNumber: "5511988887777@s.whatsapp.net", name: "Maria Souza" }]);

    assert.deepEqual(contacts.search("jose"), [{ name: "José da Silva", number: "559391174309", jid: "559391174309@s.whatsapp.net" }]);
    assert.deepEqual(contacts.search("maria"), [{ name: "Maria Souza", number: "5511988887777", jid: "5511988887777@s.whatsapp.net" }]);
    assert.equal(store.data.length, 2);
});

test("busca sem acento e sem maiúscula, pelo nome, pelo apelido do perfil ou pelo número", () => {
    const contacts = createContacts(memoryStore());
    contacts.upsert([
        { id: "5593911110000@s.whatsapp.net", name: "João Ávila" },
        { id: "5593922220000@s.whatsapp.net", notify: "Joana" },
        { id: "5511933330000@s.whatsapp.net", name: "Pedro" },
    ]);

    assert.deepEqual(contacts.search("JOAO").map((c) => c.name), ["João Ávila"]);
    assert.deepEqual(contacts.search("jo").map((c) => c.name), ["Joana", "João Ávila"]);
    assert.deepEqual(contacts.search("93 3333").map((c) => c.name), []);
    assert.deepEqual(contacts.search("3333-0000").map((c) => c.name), ["Pedro"]);
});

test("ignora grupo, broadcast e contato sem nome nem número", () => {
    const contacts = createContacts(memoryStore());
    contacts.upsert([
        { id: "120363000@g.us", name: "Grupo da família" },
        { id: "status@broadcast", name: "Status" },
        { id: "999@lid" },
    ]);
    assert.deepEqual(contacts.search(""), []);
});

test("começa com o que estava guardado", () => {
    const contacts = createContacts(memoryStore([{ id: "5593911110000@s.whatsapp.net", name: "João" }]));
    assert.equal(contacts.count(), 1);
    assert.equal(contacts.search("joao")[0].number, "5593911110000");
});

test("número ditado: com e sem o nono dígito do Brasil, e o 55 quando falta", () => {
    assert.deepEqual(phoneCandidates("+55 93 9117-4309"), ["559391174309", "5593991174309"]);
    assert.deepEqual(phoneCandidates("(93) 99117-4309"), ["5593991174309", "559391174309"]);
    assert.deepEqual(phoneCandidates("+1 415 555 0100"), ["14155550100"]);
    assert.deepEqual(phoneCandidates("abc"), []);
});

test("atualização parcial (sem nome) não apaga o nome salvo", () => {
    const contacts = createContacts(memoryStore());
    contacts.upsert([{ id: "5593911110000@s.whatsapp.net", name: "João" }]);
    contacts.upsert([{ id: "5593911110000@s.whatsapp.net", name: undefined, notify: "Jão", imgUrl: "changed" }]);
    assert.equal(contacts.search("joao")[0]?.name, "João");
});

test("busca por número só com 4 dígitos ou mais (1 a 3 não traz todo mundo)", () => {
    const contacts = createContacts(memoryStore());
    contacts.upsert([{ id: "5593911110000@s.whatsapp.net", name: "João" }, { id: "5511922220000@s.whatsapp.net", name: "Pedro" }]);
    assert.deepEqual(contacts.search("9"), []);
    assert.deepEqual(contacts.search("93"), []);
    assert.deepEqual(contacts.search("9111").map((c) => c.name), ["João"]);
});

test("número curto demais e número estrangeiro (sem a regra do nono dígito)", () => {
    assert.deepEqual(phoneCandidates("12345"), []);
    assert.deepEqual(phoneCandidates("+44 7911 123456"), ["447911123456"]);
});
