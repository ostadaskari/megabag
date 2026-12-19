<div class="container-fluid p-3 store-fulfillment">
    <div class="d-flex flex-row flex-wrap align-items-center justify-content-between titleTop">
        <h2>Store Orders Fulfillment</h2>
        <span class="small opacity-75">Paid orders awaiting warehouse issue</span>
    </div>
    <div class="alert alert-info d-flex align-items-start gap-2 fulfillment-intro" role="note" dir="rtl">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-info-circle-fill" viewBox="0 0 16 16" aria-hidden="true">
            <path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16m.93-9.412-1 4.705c-.07.34.029.533.304.533.194 0 .487-.07.686-.246l-.088.416c-.287.346-.92.598-1.465.598-.703 0-1.002-.422-.808-1.319l.738-3.468c.064-.293.006-.399-.287-.47l-.451-.081.082-.381 2.29-.287zM8 5.5a1 1 0 1 1 0-2 1 1 0 0 1 0 2"/>
        </svg>
        <span>در این بخش سفارش‌های پرداخت‌شده را برای تأمین از انبار می‌بینید. تعداد باقی‌مانده را بررسی و از Lotهای مجاز تخصیص دهید؛ هر کالا را می‌توان از چند Lot تأمین کرد. با ثبت موفق خروج، موجودی و رزرو به همان میزان به‌روزرسانی می‌شود و در خروج جزئی، باقی‌مانده سفارش رزرو می‌ماند.</span>
    </div>

    <?php if (!empty($success)): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php foreach ($errors as $error): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endforeach; ?>

    <section class="card mb-4 fulfillment-orders-card">
        <div class="card-header fulfillment-orders-header"><strong>Orders awaiting warehouse fulfillment</strong><span class="fulfillment-count-badge"><?= count($orders) ?></span></div>
        <?php if (!$orders): ?><div class="card-body text-muted fulfillment-orders-empty">There are no paid orders with an active reservation to fulfill.</div><?php else: ?>
            <div class="table-responsive"><table class="table table-hover align-middle mb-0 fulfillment-table">
                <thead><tr><th>Order</th><th>Created</th><th>Payment</th><th>Reservation</th><th>Items</th><th>Requested units</th><th>Issued</th><th>Remaining</th><th>Fulfillment</th><th></th></tr></thead>
                <tbody><?php foreach ($orders as $candidate): ?><tr>
                    <td><?= htmlspecialchars((string) ($candidate['order_number'] ?: ('#' . $candidate['external_order_id'])), ENT_QUOTES, 'UTF-8') ?><br><small class="text-muted">ShirazChip #<?= (int) $candidate['external_order_id'] ?></small></td>
                    <td class="text-nowrap"><?= htmlspecialchars((string) $candidate['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><span class="fulfillment-badge paid">Paid</span></td>
                    <td><span class="fulfillment-badge paid"><?= htmlspecialchars((string) $candidate['reservation_state'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><?= (int) $candidate['item_count'] ?></td><td><?= (int) $candidate['requested_qty'] ?></td><td><?= (int) $candidate['fulfilled_qty'] ?></td><td><?= (int) $candidate['remaining_qty'] ?></td>
                    <td><span class="fulfillment-badge <?= $candidate['order_state'] === 'partially_fulfilled' ? 'partial' : 'ready' ?>"><?= htmlspecialchars((string) $candidate['order_state'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><a class="btn btn-sm btn-primary" href="../auth/dashboard.php?page=store_fulfillment&amp;order_id=<?= (int) $candidate['id'] ?>">Details / Fulfill</a></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <?php if ($selectedOrder): ?>
        <div class="alert alert-secondary">Order <strong><?= htmlspecialchars((string) $selectedOrder['order_number'], ENT_QUOTES, 'UTF-8') ?></strong> (ShirazChip #<?= (int) $selectedOrder['external_order_id'] ?>) · <?= htmlspecialchars((string) $selectedOrder['created_at'], ENT_QUOTES, 'UTF-8') ?></div>
        <form method="POST" action="../auth/dashboard.php?page=store_fulfillment" id="store-fulfillment-form">
            <?php generate_csrf_token(); ?>
            <input type="hidden" name="store_order_id" value="<?= (int) $selectedOrder['id'] ?>">
            <input type="hidden" name="reservation_id" value="<?= (int) $selectedOrder['reservation_id'] ?>">
            <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars($fulfillmentIdempotencyKey, ENT_QUOTES, 'UTF-8') ?>">
            <?php foreach ($items as $item): ?>
                <section class="card fulfillment-card">
                    <div class="card-header d-flex justify-content-between">
                        <strong><?= htmlspecialchars((string) ($item['part_number_snapshot'] ?: ('Product ' . $item['product_id'])), ENT_QUOTES, 'UTF-8') ?></strong>
                        <span>Ordered: <?= (int) $item['agreed_qty'] ?> · Previously issued: <?= (int) $item['order_fulfilled_qty'] ?> · Remaining: <?= (int) $item['qty_remaining'] ?></span>
                    </div>
                    <div class="card-body">
                        <?php if (!$item['lots']): ?>
                            <div class="alert alert-warning">No unlocked physical lots are currently available for this product.</div>
                        <?php endif; ?>
                        <div class="allocation-rows" data-reservation-item="<?= (int) $item['reservation_item_id'] ?>" data-max-quantity="<?= (int) $item['qty_remaining'] ?>">
                            <div class="row g-2 align-items-end allocation-row mb-2">
                                <div class="col-md-7">
                                    <label class="form-label">Physical lot</label>
                                    <select class="form-select lot-select" name="allocations[<?= (int) $item['reservation_item_id'] ?>][lot_id][]">
                                        <option value="">Select lot</option>
                                        <?php foreach ($item['lots'] as $lot): ?>
                                            <option value="<?= (int) $lot['id'] ?>" data-available="<?= (int) $lot['qty_available'] ?>"><?= htmlspecialchars((string) $lot['x_code'], ENT_QUOTES, 'UTF-8') ?> — physical quantity <?= (int) $lot['qty_available'] ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Quantity</label>
                                    <input type="number" class="form-control lot-quantity" name="allocations[<?= (int) $item['reservation_item_id'] ?>][qty][]" min="0" max="<?= (int) $item['qty_remaining'] ?>" value="0">
                                </div>
                                <div class="col-md-2"><button type="button" class="btn btn-outline-secondary add-lot-row">Add lot</button></div>
                            </div>
                        </div>
                        <div class="allocation-status small text-muted" aria-live="polite">No quantity allocated yet.</div>
                        <template class="allocation-template">
                            <div class="row g-2 align-items-end allocation-row mb-2">
                                <div class="col-md-7">
                                    <label class="form-label">Additional physical lot</label>
                                    <select class="form-select lot-select" name="allocations[<?= (int) $item['reservation_item_id'] ?>][lot_id][]">
                                        <option value="">Select lot</option>
                                        <?php foreach ($item['lots'] as $lot): ?>
                                            <option value="<?= (int) $lot['id'] ?>" data-available="<?= (int) $lot['qty_available'] ?>"><?= htmlspecialchars((string) $lot['x_code'], ENT_QUOTES, 'UTF-8') ?> — physical quantity <?= (int) $lot['qty_available'] ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Quantity</label>
                                    <input type="number" class="form-control lot-quantity" name="allocations[<?= (int) $item['reservation_item_id'] ?>][qty][]" min="0" max="<?= (int) $item['qty_remaining'] ?>" value="0">
                                </div>
                                <div class="col-md-2"><button type="button" class="btn btn-outline-danger remove-lot-row">Remove</button></div>
                            </div>
                        </template>
                    </div>
                </section>
            <?php endforeach; ?>
            <div class="mb-3">
                <label for="fulfillment-notes" class="form-label">Operator notes</label>
                <textarea id="fulfillment-notes" name="notes" class="form-control" maxlength="4000"></textarea>
            </div>
            <button type="submit" class="btn btn-primary" <?= !$items ? 'disabled' : '' ?>>Commit fulfillment</button>
        </form>
        <script>
            const fulfillmentForm = document.getElementById('store-fulfillment-form');

            function validateAllocationGroup(group) {
                const rows = [...group.querySelectorAll('.allocation-row')];
                const lots = new Map();
                let total = 0;
                let error = '';
                rows.forEach(row => {
                    const select = row.querySelector('.lot-select');
                    const quantity = row.querySelector('.lot-quantity');
                    const qty = Math.max(0, Number(quantity.value) || 0);
                    quantity.setCustomValidity('');
                    select.setCustomValidity('');
                    total += qty;
                    if (qty > 0 && !select.value) {
                        select.setCustomValidity('برای مقدار مثبت، Lot را انتخاب کنید.');
                        error = 'برای هر مقدار مثبت باید یک Lot انتخاب شود.';
                    }
                    if (qty > 0 && select.value) {
                        const option = select.selectedOptions[0];
                        const lotId = select.value;
                        const current = lots.get(lotId) || { qty: 0, available: Number(option.dataset.available) || 0, quantities: [] };
                        current.qty += qty;
                        current.quantities.push(quantity);
                        lots.set(lotId, current);
                    }
                });
                if (total > Number(group.dataset.maxQuantity)) {
                    error = 'مجموع تخصیص از مقدار باقی‌مانده سفارش بیشتر است.';
                    const lastEntered = rows.map(row => row.querySelector('.lot-quantity')).reverse().find(input => Number(input.value) > 0);
                    if (lastEntered) lastEntered.setCustomValidity(error);
                }
                lots.forEach(lot => {
                    if (lot.qty > lot.available) {
                        error = 'مجموع تخصیص از موجودی Lot انتخاب‌شده بیشتر است.';
                        lot.quantities.forEach(input => input.setCustomValidity(error));
                    }
                });
                const status = group.parentElement.querySelector('.allocation-status');
                if (status) {
                    status.textContent = error || (total > 0 ? `Allocated ${total} of ${group.dataset.maxQuantity} remaining units.` : 'No quantity allocated yet.');
                    status.classList.toggle('text-danger', Boolean(error));
                    status.classList.toggle('text-muted', !error);
                }
                return !error;
            }

            fulfillmentForm.addEventListener('input', event => {
                const group = event.target.closest('.allocation-rows');
                if (group) validateAllocationGroup(group);
            });
            fulfillmentForm.addEventListener('change', event => {
                const group = event.target.closest('.allocation-rows');
                if (group) validateAllocationGroup(group);
            });
            fulfillmentForm.addEventListener('submit', event => {
                let valid = true;
                fulfillmentForm.querySelectorAll('.allocation-rows').forEach(group => {
                    if (!validateAllocationGroup(group)) valid = false;
                });
                if (!valid) {
                    event.preventDefault();
                    fulfillmentForm.reportValidity();
                    return;
                }
                fulfillmentForm.querySelectorAll('.allocation-row').forEach(row => {
                    const quantity = row.querySelector('.lot-quantity');
                    if ((Number(quantity.value) || 0) === 0) {
                        row.querySelector('.lot-select').disabled = true;
                        quantity.disabled = true;
                    }
                });
            });

            document.addEventListener('click', function (event) {
                const add = event.target.closest('.add-lot-row');
                if (add) {
                    const section = add.closest('.card-body');
                    const template = section.querySelector('.allocation-template');
                    section.querySelector('.allocation-rows').appendChild(template.content.cloneNode(true));
                    validateAllocationGroup(section.querySelector('.allocation-rows'));
                    return;
                }
                const remove = event.target.closest('.remove-lot-row');
                if (remove) {
                    const group = remove.closest('.allocation-rows');
                    remove.closest('.allocation-row').remove();
                    validateAllocationGroup(group);
                }
            });
        </script>
    <?php endif; ?>
</div>
