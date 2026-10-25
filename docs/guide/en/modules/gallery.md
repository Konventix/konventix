# Gallery (gallery)

The gallery keeps a brand's photos, for example the pictures of the last LAN.
You upload photos, write captions, decide who may see a gallery, and publish it.
Visitors scroll through a grid of pictures, open one at full size, like it and
comment on it.

**Switchable per brand** (module switch, see
[Setting up a brand](../03-setting-up-a-brand.md#modules); only operator users
can use the switch).

## Who works with it

- **Gallery Editor** and **Brand Admin** create galleries, upload images and
  publish.
- **Moderator** and **Brand Admin** handle reported images and comments.
- Visitors and participants look at the pictures. Liking and commenting need an
  account. What someone sees depends on the gallery's visibility.

The operator grants roles, see
[Roles and users](../06-roles-and-users.md).

## Where to find it

- Console: **Gallery › Galleries** (`/admin/galleries`), visible only when the
  module is on for the selected brand.
- On the brand: the menu entry **Gallery** (`/gallery`); a single gallery lives
  at `/gallery/<address>`.
- On the page of an event that is over: the section **Photos** with the
  galleries assigned to that event.
- In your own pages: the blocks **Galleries** and **Gallery slider** in the page
  editor under **Content › Pages**.

## Key terms

- **Draft** and **Published** — A new gallery is a draft and only visible in the
  console. Publishing needs at least one fully processed image.
- **Visible to** — **Everyone**, **Members** (anyone signed in on the brand) or
  **Event participants** (a valid registration, ticket or accepted shift; you
  must choose an **Event** for this). Someone who may not see a gallery gets a
  "not found" page.
- **Event** — optional; assigns the gallery to an event.
- **Cover** — the picture on the tile; without a choice it is the **First
  image**.
- **Caption** and **Alt text** — everybody sees the caption; the alt text stands
  in for the picture for screen readers.
- **Comments** — **Comments off**, **Comments visible at once** or **Comments
  visible after approval**.

## Everyday tasks

**Create and fill a gallery**

1. Choose **Gallery › Galleries › New gallery**. Enter the **Name** (the
   **Address** follows it until you change it yourself), choose **Visible to**,
   the **Event** if needed and the setting under **Comments**, then **Save**.
2. The **Images** section now appears. Drag photos onto **Drop photos here or
   choose files**. JPEG, PNG and WebP up to 30 MB are accepted; export HEIC
   photos as JPEG first. An image shows **Processing…** until it is ready.
3. Fill in **Caption** and **Alt text** for each image. Without an order of your
   own Konventix sorts by capture time; drag the images or use the arrow buttons
   to set the order yourself.
4. In the **Publishing** card, click **Publish**.

**Tidy up images** — Select images, then **Remove selected** or **Move
selected** to another gallery of the same brand (the list **Move to…**).

**Withdraw a gallery** — **Unpublish** turns it back into a draft; images and
comments are kept.

## Good to know

- Only people with the gallery permission can upload; participants cannot.
- When a gallery switches between public and restricted (through **Visible to**
  or by **Unpublish**), Konventix moves the image files in the background
  (status **Moving…**). Restricted galleries are never reachable through a public
  image address.
- **Delete** removes the gallery with all its images, comments and reports for
  good.
- Reported images land in moderation under **Platform › Moderation**; on the
  gallery's page a button showing the number of open reports leads there.
- The section **Photos** on the event page only appears once the event is over.

## Try it on the demo brand

- In the menu open **Gallery**, then the gallery **Impressionen: Demo-LAN
  Rückblick**: six images with captions and alt texts (one lacks only the
  caption), the cover is the final, and three images carry comments. Because it
  is assigned to that event, the section **Photos** on the page of **Demo-LAN
  Rückblick** shows it; on the home page it runs as a slider.
- **Demo-LAN Archiv** has a members-only gallery (**Erinnerungen: Demo-LAN
  Archiv**) whose comments become visible only after approval: as a guest you do
  not see it, signed in as **Anna Demo** you do. One comment waits for approval
  under **Platform › Moderation**. (Whoever set up the demo brand gives you the
  demo persons' login details.)
- **Demo-LAN Live** has the gallery **Eindrücke von der Demo-LAN Live** as a
  draft, visible to participants once you publish it.
- Console, **Gallery › Galleries**: look at how captions, alt texts, cover and
  order are set in the Rückblick gallery. Then create a gallery of your own,
  upload two or three images, publish it and withdraw it again.

## Further reading

- [Event (event)](event.md) and [Platform (platform)](platform.md): event page,
  page editor, media, moderation
- [Setting up a brand](../03-setting-up-a-brand.md) and
  [Roles and users](../06-roles-and-users.md)
- For developers:
  [`app-modules/gallery/SPEC.md`](../../../../app-modules/gallery/SPEC.md); why
  images are delivered protected:
  [ADR-0077](../../../decisions/0077-galleries-and-protected-media.md)
