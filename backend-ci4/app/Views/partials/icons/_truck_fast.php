<?php
// app/Views/partials/icons/_truck_fast.php
// The fast truck (approved design; do not redraw): sidebar Orders (Owner) and Deliveries (Supplier).
// Drawn in the text colour (currentColor) at 1em, aligned like the bi- font icons (no CSS of its own).
// Decorative: the link next to it carries the label.
//
// A view sees its parent view's data, so callers always pass both:
//   $filled  true: the filled truck (the active item's icon-fill slot); false: the outline
//   $class   extra classes on the <svg>, e.g. 'icon-outline' / 'icon-fill' ('' for none)
$filled = ! empty($filled);
$class  = trim((string) ($class ?? ''));
$attrs  = ($class !== '' ? ' class="' . esc($class, 'attr') . '"' : '') . ' style="vertical-align:-.125em" aria-hidden="true" focusable="false"';
?>
<?php if ($filled): ?>
<svg<?= $attrs ?> xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="1em" height="1em"><path fill="currentColor" d="M4.5 3.5H11V10.4H4.5Z"/><path fill="currentColor" fill-rule="evenodd" d="M11 6H13.3L15.2 8.6V10.4H11ZM11.9 7H12.95L14.05 8.55H11.9Z"/><circle fill="currentColor" cx="6.5" cy="11.75" r="1.05"/><circle fill="currentColor" cx="13.2" cy="11.75" r="1.05"/><path fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" d="M0.8 6H3.2M1.6 9H3.2"/></svg>
<?php else: ?>
<svg<?= $attrs ?> xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="1em" height="1em" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path stroke-width="1.1" d="M4.5 3.5H11V10.4H4.5Z"/><path stroke-width="1.1" d="M11 6H13.3L15.2 8.6V10.4H11"/><path stroke-width=".55" d="M11.9 7H12.95L14.05 8.55H11.9Z"/><circle stroke-width="1.1" cx="6.5" cy="11.6" r=".95"/><circle stroke-width="1.1" cx="13.2" cy="11.6" r=".95"/><path stroke-width="1.1" d="M0.8 6H3.2M1.6 9H3.2"/></svg>
<?php endif; ?>
