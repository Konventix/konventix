# FAQ — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

- [x] Module skeleton, gate, permission and default role (FAQ-Redaktion).
- [x] Data model (`faq_categories`, `faq_entries`) and the audited Actions, slugs unique across both tables.
- [x] `FaqMarkdown` with the `media:` rewrite and media usage records.
- [x] Public `/help` page, search, legacy redirects (`/faq`, `/help/{category}`), SSR, guest page cache.
- [x] Console: categories, questions, order, publishing, Markdown editor with preview and image upload, demo seed for the LAN.
- [x] Support-form hint through the slot `support.form.before`.
- [x] Token API (upsert categories and questions with images, list endpoints).
- [x] Migration (`contrib/eventula-migration`: extract-help, converted Markdown review, `--step help`, verify-help).
- [x] Documentation: SPEC, operations notes, runbook step 12.
- [ ] Release 0.25.0: staging run of the help step with a human review of the converted texts, then production (release procedure).

## Later

- [ ] FAQ excerpt block for pages (D-FAQ-14).
- [ ] Entry feedback ("war das hilfreich?").
- [ ] Several languages per entry.
- [ ] Versioning of answers.
- [ ] Drag-and-drop ordering (today: up/down buttons).
- [ ] Footer link suggested on module activation, so the operator does not forget D-FAQ-10.
- [ ] Image picker over existing library images in the editor (today: upload only).
