# Templates de projeto

Cada pasta aqui é um template do "Novo projeto". Pra adicionar um,
crie `templates/<slug>/template.json`:

```json
{
  "name": "Laravel + React",
  "description": "Uma linha sobre a stack",
  "tags": ["Laravel", "React"],
  "stack": "laravel",
  "package": "laravel/react-starter-kit",
  "frontend": true
}
```

- `stack` escolhe quem sabe montar compose/override/.env/instalação:
  `laravel` (ver `app/Domain/Projects/Provisioning/LaravelStack.php`) ou
  `node` (ver `NodeStack.php`).
  Os stubs Docker dessa stack ficam em `templates/_stacks/laravel/`
  (pastas começando com `_` não são templates).
- `package` é o que vai pro `composer create-project`.
- `frontend: false` = sem container `node`/Vite (ex.: API pura).

Stack `node` (front sem backend): em vez de `package`, `create` é o
pacote `create-*` + flags pra rodar sem perguntas. O Cockpit roda
`npx <create> <pasta> <flags>` e `npm install`, faz o commit inicial e
sobe o dev server com o compose local do NodeStack:

```json
{
  "name": "Vue",
  "stack": "node",
  "create": ["create-vue@latest", "--typescript", "--router", "--pinia"]
}
```
