# SocialFlow — notes for Adam, the coding agent

- App: PHP + MySQL backend (`*.php`), React front end in `app.jsx` compiled to `app.js` with `npm run build`.
- After changing `app.jsx`: run `npm run build`, then bump the `app.js?v=` number in `index.html` (both files are committed).
- The VPS pulls `main` every 2 minutes, so `main` is live. Never push to `main`; always open a pull request.
- Keep changes small and focused on the request. Don't reformat unrelated code.
- New design styles live in the `NB_CSS` string (search for `.sf-sec-title::before{display:none}`); mobile rules use `@media (max-width:760px)`.
- Permissions: respect roles (admin, account_director, account_manager, accountant, …) the same way existing code does.
- Never commit secrets; `config.php` is server-only (see `config.example.php`).
- Run `php -l` on every PHP file you change.
