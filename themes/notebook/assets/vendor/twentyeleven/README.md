# Twenty Eleven (third-party CSS)

`base.css` — производная от CSS темы WordPress **Twenty Eleven** (GPL-2.0-or-later),
используется как визуальная база темы `notebook` («Тетрадь»).

- Источник: https://wordpress.org/themes/twentyeleven/
- Лицензия: см. `LICENSE` в этой папке (https://www.gnu.org/licenses/gpl-2.0.html)

Отличия от исходника:

- файл обёрнут в каскадный слой `@layer theme` (см. `public/assets/css/layers.css`);
- удалены `!important` в правилах, где хватает слоя/специфичности;
- собственная вёрстка и переопределения темы находятся в `../../notebook.css`
  и `../../../../default/assets/theme.css` (базовая тема).

Файл не следует править под задачи темы — для этого есть `notebook.css`.
