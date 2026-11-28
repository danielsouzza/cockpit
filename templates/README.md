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

- `stack` escolhe quem sabe montar compose/override/.env/instalação —
  hoje só `laravel` (ver `app/Domain/Projects/Provisioning/LaravelStack.php`).
  Os stubs Docker dessa stack ficam em `templates/_stacks/laravel/`
  (pastas começando com `_` não são templates).
- `package` é o que vai pro `composer create-project`.
- `frontend: false` = sem container `node`/Vite (ex.: API pura).
