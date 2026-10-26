# Help and FAQ (faq)

A brand's help page: categories with questions and answers, searchable, at
`/help`. What participants keep asking (directions, what to bring, lost ticket)
you answer once here instead of mail by mail.

**Switchable per brand** (module switch, see
[Setting up a brand](../03-setting-up-a-brand.md#modules); only operator users
can use the switch).

## Who works with it

- **FAQ-Redaktion** and **Brand Admin** maintain categories and questions.
  Images in answers can only be uploaded by someone who may manage media:
  **Brand Admin** can, **FAQ-Redaktion** cannot.
- Visitors and participants read and search.

The operator grants roles, see
[Roles and users](../06-roles-and-users.md).

## Where to find it

- Console: **Help › Help/FAQ** (`/admin/faq`), visible only when the module is on
  for the selected brand. The sidebar calls the group "Help".
- Public: `/help`, page title **Help**. `/faq` and `/help/<category>` redirect to
  the help page.
- There is no menu entry by itself. Add a link to `/help` under **Content ›
  Menu** or **Content › Footer**.
- In the support dialog (button **Feedback**) "Have you already looked in the
  help?" appears with **Open the help** as soon as the person may see at least
  one question.

## Key terms

- **Category** — a heading with a **Description**; the questions sit below it.
- **Question** and **Answer** — you write the answer in Markdown (headings,
  lists, links, tables; raw HTML is stripped).
- **Link part** — the part of the address, e.g. `/help#directions`. Leave it
  empty and Konventix generates it from the title or the question. Questions
  unfold when clicked; **Copy link** in an opened question gives you the address
  to share.
- **Published** — without the tick a category or question is a **Draft**. New
  things always start as a draft.
- **Visible to** — **Everyone** or **Signed-in members of the brand**. Questions
  for members carry the tag **Members only** on the public page.
- **Sort order** — set with the arrows in the table and saved with **Save
  order**.

## Everyday tasks

**Publish a question**

1. Open **Help › Help/FAQ** and create a category with **New category**:
   **Title**, optionally **Description**, tick **Published**, **Save**.
2. In the category click **New question**: **Question**, **Answer** (tabs
   **Write** and **Preview**), **Visible to**, **Published**, **Save**.
3. Open `/help` as a guest and check the result.

**Put an image into an answer** — **Insert image**, then fill in **Image
description** (it is the alt text). The image lands in the brand's media
library.

**Change the order** — arrows in the column **Sort order**, then **Save order**;
this works for categories (overview) and for questions (inside the category).

## Good to know

- A category without a visible question is hidden.
- Drafts and members-only questions appear for guests neither on the page nor in
  the search (**Search the help**, `/help?q=`).
- A change shows on `/help` at once, for guests too.
- Deleting a category deletes all its questions; Konventix asks first.
- Answers are single-language (the brand's language), and earlier versions of an
  answer are not kept.
- Questions from another system, e.g. from Eventula, can be imported through the
  token API, see [Extensibility](extensibility.md).

## Try it on the demo brand

- Open **Help** on the demo brand (menu entry **Hilfe**) without signing in: the
  categories **Tickets und Anmeldung**, **Anreise und vor Ort** and
  **Turniere**, the published questions, the search and an answer with a
  picture.
- Sign in as **Anna Demo**. An additional question for members appears, tagged
  **Members only**. (Whoever set up the demo brand gives you the demo persons'
  login details.)
- Console, **Help › Help/FAQ**: four categories with twelve questions. There you
  also see the drafts that visitors do not see: the category **Hinweise für die
  Crew** (column **Status**) and a question about coupons (by the missing tick
  in the column **Published**). Publish them, or create a question of your own,
  and check `/help` afterwards.
- Open the **Feedback** button: the hint to the help appears because the demo
  brand has questions.

## Further reading

- [Support (support)](support.md): what happens when the help is not enough
- [Extensibility (extensibility)](extensibility.md): token API for imports
- [Setting up a brand](../03-setting-up-a-brand.md#footer-pages-and-menu): menu
  and footer
- For developers:
  [`app-modules/faq/SPEC.md`](../../../../app-modules/faq/SPEC.md) and the
  [module design](../../../superpowers/specs/2026-10-15-faq-module-design.md)
