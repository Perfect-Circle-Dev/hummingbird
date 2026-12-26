<?php
// "My order" page: search, favorites, the household's order for this month,
// the list saved for next month, and submit.
declare(strict_types=1);

function page_order(array $member, bool $isPost): void
{
    $cycle = current_cycle();
    $open = $cycle && $cycle['status'] === 'open';
    $householdId = (int) $member['household_id'];
    $order = $cycle ? household_order((int) $cycle['id'], $householdId) : null;
    // Every household also has a "saved for next month" list, whatever state this month
    // is in. When the organizer opens the next month, that list becomes its order.
    $nextOrder = household_order((int) next_cycle()['id'], $householdId);
    $query = trim((string) ($_REQUEST['q'] ?? ''));
    // A category picked from the "browse" links (see CATEGORIES in src/orders.php). A search wins
    // over it, so the two are never shown at once.
    $cat = (string) ($_REQUEST['cat'] ?? '');
    if ($query !== '' || !isset(CATEGORIES[$cat])) {
        $cat = '';
    }
    // Where to go back to after a button is pressed: the same search or category.
    $back = '/?a=order' . ($query !== '' ? '&q=' . urlencode($query) : ($cat !== '' ? '&cat=' . $cat : ''));

    if ($isPost) {
        $do = (string) ($_POST['do'] ?? '');
        $variantId = (int) ($_POST['variant_id'] ?? 0);
        $lineId = (int) ($_POST['line_id'] ?? 0);
        $qty = (int) ($_POST['qty'] ?? 0);
        if ($do === 'fav') {
            toggle_favorite((int) $member['id'], $variantId);
        } elseif ($do === 'later') {
            order_add($nextOrder, $variantId, (int) $member['id']);
        } elseif ($do === 'qty_later') {
            order_set_qty($nextOrder, $lineId, $qty);
        } elseif ($open && $do === 'add') {
            order_add($order, $variantId, (int) $member['id']);
        } elseif ($open && $do === 'qty') {
            order_set_qty($order, $lineId, $qty);
        } elseif ($open && $do === 'submit') {
            // The note typed in "Order Note" goes to Brent by email and is not kept on the order.
            $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, ORDER_NOTE_MAX);
            // An order that is already submitted and unchanged is not sent again: pressing
            // "Order Submitted" only sends the note, if one was typed.
            $alreadyIn = $order['status'] === 'submitted';
            // An empty order that was never submitted can't be sent. The button is switched
            // off for it on the page; this is the same rule for a press that gets here anyway.
            if (!order_can_submit($order, order_summary($order))) {
                redirect($back);
            }
            if (!$alreadyIn) {
                order_submit($order, $cycle, $note);
            }
            if ($note !== '') {
                order_note_send($member, $cycle, $note);
            }
            if ($alreadyIn) {
                // Back to the order itself, where "Note Sent" shows in the note box.
                redirect('/?a=order' . ($note !== '' ? '&note=1' : '') . '#order');
            }
            redirect('/?a=order&sent=1' . ($note !== '' ? '&note=1' : ''));
        }
        redirect($back);
    }

    $favorites = favorites_for((int) $member['id']);
    $favoriteIds = array_column($favorites, 'id');
    // How many of each size the household already has: on this month's order (only while it can
    // still be changed) and on the list for next month. The Add and Save buttons show these.
    $onOrder = $open ? array_column(order_lines((int) $order['id']), 'qty', 'variant_id') : [];
    $onSaved = array_column(order_lines((int) $nextOrder['id']), 'qty', 'variant_id');
    $results = $cat !== '' ? category_items($cat) : search_catalog($query);

    // The star, Add and Save buttons for one size of one product. Used by the favorites rows and
    // by the size rows of a product card, so the two can never drift apart.
    $itemButtons = function (array $v) use ($favoriteIds, $open, $query, $cat, $onOrder, $onSaved): void {
        $isFav = in_array($v['id'], $favoriteIds);
        $what = $v['product_title'] . ', ' . $v['title'];
        // Once some are on the order the button says how many, and stays that way: "1 Added",
        // then "2 Added" when it is pressed again. The same for the next-month list.
        $added = (int) ($onOrder[$v['id']] ?? 0);
        $saved = (int) ($onSaved[$v['id']] ?? 0);
        ?>
          <form method="post" action="/?a=order">
            <?= csrf_field() ?>
            <input type="hidden" name="q" value="<?= e($query) ?>">
            <input type="hidden" name="cat" value="<?= e($cat) ?>">
            <input type="hidden" name="variant_id" value="<?= (int) $v['id'] ?>">
            <button class="star<?= $isFav ? ' on' : '' ?>" name="do" value="fav" aria-label="<?= $isFav ? 'Remove from favorites' : 'Add to favorites' ?>: <?= e($v['product_title'] . ', ' . $v['title']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3l-5.6 2.9 1.1-6.2L3 9.6l6.2-.9z"/></svg></button>
            <?php if ($open): ?><button class="btn" name="do" value="add" aria-label="<?= $added ? $added . ' on your order, add another' : 'Add' ?>: <?= e($what) ?>"><?= $added ? $added . ' Added' : 'Add' ?></button><?php endif; ?>
            <button class="btn<?= $open ? ' quiet' : '' ?>" name="do" value="later" aria-label="<?= $saved ? $saved . ' saved for next month, save another' : 'Save for next month' ?>: <?= e($what) ?>"><?= $saved ? $saved . ' Saved' : 'Save for next month' ?></button>
          </form>
          <?php // Under the buttons: split it with others, and jump to the order or the saved list once it is on one. ?>
          <div class="item-links">
            <?php if ($v['size_amount']): ?>
              <a class="note" href="/?a=shares&amp;start=<?= (int) $v['id'] ?>">Share it</a>
            <?php endif; ?>
            <?php if ($added): ?><a class="note" href="#order">View order</a><?php endif; ?>
            <?php if ($saved): ?><a class="note" href="#saved">View saved</a><?php endif; ?>
          </div>
        <?php
    };

    // One product in the search results or a category: its name once, a "Description" link
    // that opens Hummingbird's description in a small pop-up, then a row for each size with
    // its price and its own buttons. $p comes from group_by_product().
    $productCard = function (array $p) use ($itemButtons): void {
        // The line under the name: "Organic · Raw · Origin: Oregon", with whichever parts apply.
        $facts = array_filter([$p['organic'] ? 'Organic' : '', $p['raw'] ? 'Raw' : '', $p['origin'] !== '' ? 'Origin: ' . $p['origin'] : '']);
        ?>
        <div class="product">
          <div class="product-head">
            <span class="item-name"><?= e($p['title']) ?></span>
            <?php if ($p['description'] !== ''): // a <details>, so it opens and closes without the script ?>
            <details class="desc">
              <summary>Description</summary>
              <div class="desc-box">
                <p class="desc-title"><?= e($p['title']) ?></p>
                <?php foreach (explode(PARAGRAPH_BREAK, $p['description']) as $paragraph): ?>
                  <p><?= e($paragraph) ?></p>
                <?php endforeach; ?>
                <p class="note">From Hummingbird Wholesale.</p>
              </div>
            </details>
            <?php endif; ?>
          </div>
          <?php if ($facts): ?>
            <div class="facts"><?= implode(' <span aria-hidden="true">&bull;</span> ', array_map('e', $facts)) ?></div>
          <?php endif; ?>
          <?php foreach ($p['sizes'] as $v):
              $deposit = variant_deposit_cents($v); ?>
            <div class="item">
              <div class="item-text">
                <div><span class="size-name"><?= e($v['title']) ?></span> · <?= money(member_price_cents((int) $v['list_price_cents'])) ?><?= $deposit ? ' + ' . money($deposit) . ' deposit' : '' ?></div>
                <div class="note"><?= e($v['sku']) ?><?= $v['available'] ? '' : ' · out of stock at Hummingbird right now' ?></div>
              </div>
              <?php $itemButtons($v); ?>
            </div>
          <?php endforeach; ?>
        </div>
        <?php
    };

    // One row of My favorites: a single size of a product, with the product's name.
    $itemRow = function (array $v) use ($itemButtons): void {
        $deposit = variant_deposit_cents($v);
        ?>
        <div class="item">
          <div class="item-text">
            <div class="item-name"><?= e($v['product_title']) ?></div>
            <div class="note"><?= e($v['sku']) ?> · <span class="size-name"><?= e($v['title']) ?></span> · <?= money(member_price_cents((int) $v['list_price_cents'])) ?><?= $deposit ? ' + ' . money($deposit) . ' deposit' : '' ?><?= $v['available'] ? '' : ' · out of stock at Hummingbird right now' ?></div>
          </div>
          <?php $itemButtons($v); ?>
        </div>
        <?php
    };
    $showResults = function () use ($query, $cat, $results, $productCard): void {
        if ($query === '' && $cat === '') {
            return;
        }
        // Sizes of the same product are gathered onto one card, so the count is of products.
        $products = group_by_product($results);
        $n = count($products);
        if ($cat !== '') {
            // A whole category: every size of everything in it.
            $heading = e(CATEGORIES[$cat][0]) . ': ' . ($n ? $n . ' ' . ($n === 1 ? 'item' : 'items') : 'nothing listed right now');
        } else {
            $heading = $n ? $n . ' matching ' . ($n === 1 ? 'item' : 'items')
                . (count($results) === 30 ? ' (there may be more; add a word to narrow it)' : '') : 'No items match that search.';
        }
        // The count, with a Close button at the right, under the Clear button in the box above.
        // Close puts the list away, the same as Clear. It is a plain link to this page with
        // nothing showing, so it works without the script.
        echo '<div class="results-head"><p class="note">' . $heading . '</p>'
            . '<a class="close" href="/?a=order" data-close aria-label="Close this list"><span>Close Search</span></a></div>';
        foreach ($products as $p) {
            $productCard($p);
        }
    };

    // Search-as-you-type asks for just the results, not the whole page.
    if (isset($_GET['partial'])) {
        $showResults();
        return;
    }

    // One row of an order table, used for this month's order and for the saved list.
    // "Retail price" is Hummingbird's list price; "Our price" is that less the group discount.
    // $qtyAction is the "do" value its plus and minus buttons send, or '' for no buttons.
    // On a phone the table folds down to item, quantity and total (see "order tables on a
    // narrow screen" in site.css): cells marked "wide-only" are left out there, and the
    // size, marked "narrow-only", is shown beside the item number in their place, with the
    // deposit when there is one. The role="..." labels repeat what the table tags already
    // say: some screen readers stop treating a table as one when its layout is changed,
    // and the labels keep them reading it row by row.
    $lineRow = function (array $l, string $qtyAction): void {
        ?>
        <tr role="row">
          <td class="what" role="cell"><div class="what-name"><?= e($l['product_title']) ?></div><div class="note"><?= e($l['sku']) ?><span class="narrow-only"> · <?= e($l['size']) ?></span><?= $l['out_of_stock'] ? ' · out of stock, not charged' : '' ?><?= $l['still_listed'] ? '' : ' · no longer in Hummingbird\'s catalog' ?></div><?= $l['line_deposit_cents'] ? '<div class="note narrow-only own-line">' . money($l['line_deposit_cents']) . ' deposit</div>' : '' ?></td>
          <td class="wide-only" role="cell"><?= e($l['size']) ?></td>
          <td class="center" role="cell">
            <?php if ($qtyAction !== ''): ?>
            <form method="post" action="/?a=order" class="qty">
              <?= csrf_field() ?>
              <input type="hidden" name="do" value="<?= e($qtyAction) ?>">
              <input type="hidden" name="line_id" value="<?= (int) $l['id'] ?>">
              <button name="qty" value="<?= $l['qty'] - 1 ?>" aria-label="One fewer">−</button>
              <span><?= (int) $l['qty'] ?></span>
              <button name="qty" value="<?= $l['qty'] + 1 ?>" aria-label="One more">+</button>
            </form>
            <?php else: ?><?= (int) $l['qty'] ?><?php endif; ?>
          </td>
          <td class="money wide-only" role="cell"><?= money((int) $l['list_price_cents']) ?></td>
          <td class="money wide-only" role="cell"><?= money((int) $l['unit_price_cents']) ?></td>
          <td class="money wide-only" role="cell"><?= $l['line_deposit_cents'] ? money($l['line_deposit_cents']) : 'None' ?></td>
          <td class="money total" role="cell"><?= money($l['line_cents'] + $l['line_deposit_cents']) ?></td>
        </tr>
        <?php
    };

    // One line of the sums under an order table (regular items, deposits, the amount due).
    // It is a row of the table itself, with the amount in the Total column, so that it lines
    // up with the line totals above it. The label sits under the three price columns.
    // $left is what goes in the space at the left of the row. Usually nothing is given and
    // the space is an empty cell. The first row of this month's sums passes the "Order Note"
    // cell, which is four rows tall, so the three rows under it pass '' (no cell of their own).
    $sumRow = function (string $label, int $cents, bool $due = false, ?string $left = null): void {
        ?>
        <tr class="sum<?= $due ? ' due' : '' ?>" role="row">
          <?= $left ?? '<td class="wide-only" colspan="3" role="cell"></td>' ?>
          <td class="sum-label" colspan="3" role="cell"><?= e($label) ?></td>
          <td class="money total" role="cell"><?= money($cents) ?></td>
        </tr>
        <?php
    };

    page_start('My order');
    // A closed month this household has not been marked paid for: a reminder until it is.
    past_due_notices($householdId);
    if (!$cycle) {
        echo '<div class="card"><h1>My order</h1><p>No order is open right now. You\'ll get an email when the next one opens. Until then, anything you add is saved for it, and you can set up your favorites.</p></div>';
    } elseif (!$open) {
        // Once the organizer has pressed "Order placed", the figures on this page are the confirmed ones.
        echo '<p class="notice warn">The ' . e($cycle['label']) . (!empty($cycle['placed_at'])
            ? ' order has been placed with Hummingbird and can no longer be changed. The amounts below are confirmed.'
            : ' order is locked and can no longer be changed.') . ' Anything you add now is saved for next month.</p>';
    }
    if (isset($_GET['sent'])) {
        echo '<p class="notice">Order submitted. Cool beans! A summary is on its way to your inbox.</p>';
    }
    ?>
    <div class="columns even">
      <div class="card stack find">
        <h2>Find an item</h2>
        <form method="get" action="/" class="search" id="search-form">
          <input type="hidden" name="a" value="order">
          <label for="q">Spill the beans: what are you after?</label>
          <?php // Clear sits inside the box, at its right-hand end, and shows only when there is
                // something to clear: text in the box, or a category being browsed. It is a
                // plain link to this page with nothing showing, so it works without the script.
                // With the script it empties the box on the spot and puts the cursor in it.
                $clearable = $query !== '' || $cat !== ''; ?>
          <div class="box<?= $clearable ? ' has-clear' : '' ?>">
            <input id="q" name="q" type="text" value="<?= e($query) ?>" placeholder="Try honey, almonds or G129" autocomplete="off">
            <a class="clear" id="clear-search" href="/?a=order" aria-label="Clear the search"<?= $clearable ? '' : ' hidden' ?>><span>Clear</span></a>
          </div>
          <button class="btn" type="submit">Search</button>
        </form>
        <?php // Read out by screen readers when an item is added or saved; nothing to see. ?>
        <p class="visually-hidden" id="order-said" role="status"></p>
        <div id="results" class="stack" aria-live="polite"><?php $showResults(); ?></div>
      </div>
      <?php // The right-hand column: My favorites, and Browse by category under it. ?>
      <div class="side">
      <details class="card fold" id="favorites-box" data-remember="favorites-folded" open>
        <summary><h2>My favorites <span class="note" id="favorites-count"><?= $favorites ? '(' . count($favorites) . ')' : '' ?></span></h2></summary>
        <div class="stack" id="favorites">
          <?php if (!$favorites): ?>
            <p class="note">No favorites yet. Tap the star beside any item to keep it here.</p>
          <?php endif; ?>
          <?php foreach ($favorites as $v) { $itemRow($v); } ?>
        </div>
      </details>
      <?php // Browse by category: each chip shows everything in that category in the results under
            // the search box. The link ends in #results so that, without the script, the page
            // opens at the results. It folds away like "My favorites", and site.js remembers. ?>
      <?php $categories = categories_in_use(); ?>
      <?php if ($categories): ?>
      <details class="card fold" id="cats-box" data-remember="categories-folded" data-fold-on-phone open>
        <summary><h2>Browse by category</h2></summary>
        <nav class="cats" id="cats" aria-label="Categories">
          <?php foreach ($categories as $key => $name): ?>
            <a href="/?a=order&amp;cat=<?= e($key) ?>#results"<?= $cat === $key ? ' aria-current="true"' : '' ?>><?= e($name) ?></a>
          <?php endforeach; ?>
        </nav>
      </details>
      <?php endif; ?>
      </div>
    </div>
    <div id="order-lists">
    <?php
    if ($cycle) {
        $summary = order_summary($order);
        ?>
        <div class="card stack" id="order">
          <h2><?= e($member['household_name']) ?> order for <?= e($cycle['label']) ?></h2>
          <p class="note">Due <?= e(fmt_local($cycle['due_at'])) ?><?= pickup_text($cycle) !== '' ? ' · ' . e(pickup_text($cycle)) : '' ?></p>
          <?php if (!$summary['lines'] && !$summary['shares']): ?>
            <p>Nothing on your order yet. Search above or add from your favorites.</p>
          <?php else: ?>
          <div class="scroll">
            <table class="order" role="table">
              <thead role="rowgroup"><tr role="row"><th role="columnheader">Item</th><th class="wide-only" role="columnheader">Size</th><th class="center" role="columnheader">Qty</th><th class="money wide-only" role="columnheader">Retail price</th><th class="money wide-only" role="columnheader">Our price</th><th class="money wide-only" role="columnheader">Deposit</th><th class="money total" role="columnheader">Total</th></tr></thead>
              <tbody role="rowgroup">
              <?php foreach ($summary['lines'] as $l) { $lineRow($l, $open ? 'qty' : ''); } ?>
              <?php foreach ($summary['shares'] as $s): ?>
                <tr class="share" role="row">
                  <?php $part = fmt_amount($s['amount']) . ' ' . $s['size_unit'] . ' of ' . $s['size']; ?>
                  <td class="what" role="cell"><div class="what-name"><?= e($s['product_title']) ?> <a class="share-link" href="/?a=shares#share-<?= (int) $s['share_id'] ?>" aria-label="Share: see <?= e($s['product_title']) ?> on Share items">(share)</a></div><div class="note"><?= e($s['sku']) ?> · <?= e($s['member_name']) ?><span class="narrow-only"> · <?= e($part) ?></span><?= $s['out_of_stock'] ? ' · out of stock, not charged' : '' ?></div></td>
                  <td class="wide-only" role="cell"><?= e($part) ?></td>
                  <td class="center" role="cell"></td><td class="wide-only" role="cell"></td><td class="wide-only" role="cell"></td><td class="money wide-only" role="cell">None</td>
                  <td class="money total" role="cell"><?= money($s['cost_cents']) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
              <tfoot role="rowgroup">
              <?php
              // "Order Note": a box at the left of the sums on a wide screen, and under the
              // amount due on a narrow one (see site.css). It is sent with the submit button
              // further down: form="submit-order" ties the box to that form. After a note
              // has gone, "Note Sent" sits in the middle of the empty box until the member
              // starts typing another (the placeholder of one space is how the CSS can tell
              // the box is empty).
              $noteCell = null;
              if ($open) {
                  $noteCell = '<td class="note-cell" colspan="3" rowspan="4" role="cell">'
                      . '<label for="order-note">Order Note (Gets sent to Brent)</label>'
                      . '<div class="note-box"><textarea id="order-note" name="note" form="submit-order" rows="3" maxlength="' . ORDER_NOTE_MAX . '" placeholder=" "></textarea>'
                      . (isset($_GET['note']) ? '<p class="note-sent" role="status">Note Sent</p>' : '')
                      . '</div></td>';
              }
              $below = $open ? '' : null;
              $sumRow('Regular items', $summary['items_cents'], false, $noteCell);
              $sumRow('Container deposits', $summary['deposits_cents'], false, $below);
              $sumRow('Our part of filled shares', $summary['shares_cents'], false, $below);
              $sumRow($open ? 'Estimated due at pickup' : 'Due at pickup', $summary['due_cents'], true, $below);
              ?>
              </tfoot>
            </table>
          </div>
          <?php if ($order['paid_at']): ?>
            <p class="notice"><?= e(paid_text($order['paid_at'], $order['paid_method'])) ?>. Thank you!</p>
          <?php endif; ?>
          <?php endif; ?>
          <?php if ($open): ?>
          <form method="post" action="/?a=order" class="row end" id="submit-order">
            <?= csrf_field() ?>
            <?php // Three cases: submitted; submitted and changed since; never submitted.
                  // The button's wording follows them (Brent, 2026-12-05).
                  $submitWord = $order['status'] === 'submitted' ? 'Order Submitted'
                      : ($order['submitted_at'] ? 'Update Order' : 'Submit my order'); ?>
            <p class="note grow"><?php if ($order['status'] === 'submitted'): ?>
                Submitted <?= e(fmt_local($order['submitted_at'])) ?>. If you change anything, submit again.
              <?php elseif ($order['submitted_at']): ?>
                Changed since you submitted it on <?= e(fmt_local($order['submitted_at'])) ?>. Your order will go in as it stands now. Submit again to get an updated summary by email.
              <?php else: ?>
                Not submitted yet. Submit to send your order in and get a summary by email. Anything not submitted when the order is placed stays on your list for next month.
              <?php endif; ?></p>
            <?php // Leads to the list at the foot of My household. ?>
            <a class="text-link" href="/?a=household&amp;show=orders#previous-orders">Previous orders</a>
            <?php // Switched off until something is on the order. An order that was submitted
                  // and then emptied can still be sent, as "Update Order", so Brent hears of it. ?>
            <button class="btn" name="do" value="submit"<?= order_can_submit($order, $summary) ? '' : ' disabled' ?>><?= $submitWord ?></button>
          </form>
          <?php endif; ?>
        </div>
        <?php
    }

    $saved = order_summary($nextOrder);
    ?>
    <div class="card stack" id="saved">
      <h2>Saved for next month</h2>
      <?php if (!$saved['lines']): ?>
        <p class="note">Nothing saved. If you think of something for a later order, choose "Save for next month" on the item and it will be waiting for you.</p>
      <?php else: ?>
        <p class="note"><?= $cycle ? 'These are not part of the ' . e($cycle['label']) . ' order. ' : '' ?>When the next month opens they will already be on your order. You will still need to look it over and submit it. Prices are today's and may change by then.</p>
        <div class="scroll">
          <table class="order" role="table">
            <thead role="rowgroup"><tr role="row"><th role="columnheader">Item</th><th class="wide-only" role="columnheader">Size</th><th class="center" role="columnheader">Qty</th><th class="money wide-only" role="columnheader">Retail price</th><th class="money wide-only" role="columnheader">Our price</th><th class="money wide-only" role="columnheader">Deposit</th><th class="money total" role="columnheader">Total</th></tr></thead>
            <tbody role="rowgroup">
            <?php foreach ($saved['lines'] as $l) { $lineRow($l, 'qty_later'); } ?>
            </tbody>
            <tfoot role="rowgroup">
            <?php $sumRow('Estimated total so far', $saved['items_cents'] + $saved['deposits_cents'], true); ?>
            </tfoot>
          </table>
        </div>
      <?php endif; ?>
    </div>
    </div>
    <?php
    page_end();
}
