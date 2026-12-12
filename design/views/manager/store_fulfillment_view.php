<div class="container-fluid p-3">
    <h2>Paid Store Order Fulfillment</h2>

    <?php if (!empty($success)): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php foreach ($errors as $error): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endforeach; ?>

    <form method="GET" action="../auth/dashboard.php" class="row g-2 align-items-end mb-4">
        <input type="hidden" name="page" value="store_fulfillment">
        <div class="col-md-6">
            <label for="store-order-select" class="form-label">Paid order</label>
            <select id="store-order-select" name="order_id" class="form-select" required>
                <option value="">Select an order</option>
                <?php foreach ($orders as $candidate): ?>
                    <option value="<?= (int) $candidate['id'] ?>" <?= $selectedOrder && (int) $selectedOrder['id'] === (int) $candidate['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars((string) $candidate['order_number'], ENT_QUOTES, 'UTF-8') ?> — ShirazChip #<?= (int) $candidate['external_order_id'] ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Load order</button></div>
    </form>

    <?php if ($selectedOrder): ?>
        <div class="alert alert-info">
            Order <strong><?= htmlspecialchars((string) $selectedOrder['order_number'], ENT_QUOTES, 'UTF-8') ?></strong>
            (ShirazChip order #<?= (int) $selectedOrder['external_order_id'] ?>). Allocate the quantities being fulfilled now across one or more lots. Any remaining quantity stays reserved. To mark the order fully fulfilled, allocate all remaining quantities.
        </div>
        <form method="POST" action="../auth/dashboard.php?page=store_fulfillment" id="store-fulfillment-form">
            <?php generate_csrf_token(); ?>
            <input type="hidden" name="store_order_id" value="<?= (int) $selectedOrder['id'] ?>">
            <input type="hidden" name="reservation_id" value="<?= (int) $selectedOrder['reservation_id'] ?>">
            <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars($fulfillmentIdempotencyKey, ENT_QUOTES, 'UTF-8') ?>">
            <?php foreach ($items as $item): ?>
                <section class="card mb-3">
                    <div class="card-header d-flex justify-content-between">
                        <strong><?= htmlspecialchars((string) ($item['part_number_snapshot'] ?: ('Product ' . $item['product_id'])), ENT_QUOTES, 'UTF-8') ?></strong>
                        <span>Remaining reserved quantity: <?= (int) $item['qty_remaining'] ?></span>
                    </div>
                    <div class="card-body">
                        <?php if (!$item['lots']): ?>
                            <div class="alert alert-warning">No unlocked physical lots are currently available for this product.</div>
                        <?php endif; ?>
                        <div class="allocation-rows" data-reservation-item="<?= (int) $item['reservation_item_id'] ?>">
                            <div class="row g-2 align-items-end allocation-row mb-2">
                                <div class="col-md-7">
                                    <label class="form-label">Physical lot</label>
                                    <select class="form-select" name="allocations[<?= (int) $item['reservation_item_id'] ?>][lot_id][]" required>
                                        <option value="">Select lot</option>
                                        <?php foreach ($item['lots'] as $lot): ?>
                                            <option value="<?= (int) $lot['id'] ?>"><?= htmlspecialchars((string) $lot['x_code'], ENT_QUOTES, 'UTF-8') ?> — physical quantity <?= (int) $lot['qty_available'] ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Quantity</label>
                                    <input type="number" class="form-control" name="allocations[<?= (int) $item['reservation_item_id'] ?>][qty][]" min="1" max="<?= (int) $item['qty_remaining'] ?>" required>
                                </div>
                                <div class="col-md-2"><button type="button" class="btn btn-outline-secondary add-lot-row">Add lot</button></div>
                            </div>
                        </div>
                        <template class="allocation-template">
                            <div class="row g-2 align-items-end allocation-row mb-2">
                                <div class="col-md-7">
                                    <label class="form-label">Additional physical lot</label>
                                    <select class="form-select" name="allocations[<?= (int) $item['reservation_item_id'] ?>][lot_id][]" required>
                                        <option value="">Select lot</option>
                                        <?php foreach ($item['lots'] as $lot): ?>
                                            <option value="<?= (int) $lot['id'] ?>"><?= htmlspecialchars((string) $lot['x_code'], ENT_QUOTES, 'UTF-8') ?> — physical quantity <?= (int) $lot['qty_available'] ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Quantity</label>
                                    <input type="number" class="form-control" name="allocations[<?= (int) $item['reservation_item_id'] ?>][qty][]" min="1" max="<?= (int) $item['qty_remaining'] ?>" required>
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
            document.addEventListener('click', function (event) {
                const add = event.target.closest('.add-lot-row');
                if (add) {
                    const section = add.closest('.card-body');
                    const template = section.querySelector('.allocation-template');
                    section.querySelector('.allocation-rows').appendChild(template.content.cloneNode(true));
                    return;
                }
                const remove = event.target.closest('.remove-lot-row');
                if (remove) remove.closest('.allocation-row').remove();
            });
        </script>
    <?php endif; ?>
</div>
