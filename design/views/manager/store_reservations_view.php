<div class="container-fluid py-3 reservation-review" dir="ltr">
    <div class="d-flex flex-row flex-wrap align-items-center justify-content-between titleTop">
        <div>
            <h2 class="review-heading">Unresolved Store Reservations</h2>
            <div class="small opacity-75">Review unresolved or uncertain payment reservations.</div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="review-pill">Review threshold: <?= (int) $staleMinutes ?> minutes</span>
        </div>
    </div>
    <div class="review-note d-flex align-items-start gap-2 mb-3" role="note" dir="rtl">
        <button type="button" class="reservation-help-trigger" aria-label="نمایش راهنمای رزروهای حل‌نشده" title="راهنمای این صفحه">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-info-circle-fill" viewBox="0 0 16 16">
            <path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16m.93-9.412-1 4.705c-.07.34.029.533.304.533.194 0 .487-.07.686-.246l-.088.416c-.287.346-.92.598-1.465.598-.703 0-1.002-.422-.808-1.319l.738-3.468c.064-.293.006-.399-.287-.47l-.451-.081.082-.381 2.29-.287zM8 5.5a1 1 0 1 1 0-2 1 1 0 0 1 0 2"/>
            </svg>  
          </button>
        <span>برای مشاهده راهنمای ایمنی آزادسازی، روی آیکون اطلاعات بزنید.</span>
    </div>
    <?php if ($success): ?><div class="alert alert-info"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>
    <section class="review-panel mb-4">
        <div class="review-panel-title d-flex justify-content-between align-items-center">
            <h3 class="h5 mb-0">Held reservations</h3>
            <span class="review-pill"><?= count($reservations) ?> to review</span>
        </div>
        <?php if (!$reservations): ?>
            <div class="review-empty">No reservations currently require review.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover review-table">
                    <thead><tr>
                        <th>Order</th><th>Customer / Items</th><th>Reservation</th><th>Created</th><th>Waiting</th>
                        <th>Amount</th><th>Payment</th><th>Reserved</th><th>Remaining</th><th>Last event</th><th>Last check / Error</th><th>Action</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($reservations as $row): ?>
                        <?php
                            $paymentState = (string) ($row['payment_state'] ?? 'unknown');
                            $paymentPresentation = match ($paymentState) {
                                'paid' => ['Paid', 'review-paid'],
                                'pending' => ['Pending', 'review-pending'],
                                'uncertain' => ['Uncertain', 'review-uncertain'],
                                'manual_review' => ['Needs review', 'review-uncertain'],
                                default => [ucfirst($paymentState), ''],
                            };
                        ?>
                        <tr>
                            <td><span class="review-id"><?= htmlspecialchars((string) ($row['order_number'] ?: $row['external_order_id']), ENT_QUOTES, 'UTF-8') ?></span><br><span class="review-muted">ShirazChip #<?= (int) $row['external_order_id'] ?></span></td>
                            <td><?= htmlspecialchars((string) ($row['customer_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?>
                                <details><summary>View items (<?= count($row['items']) ?>)</summary><?php foreach ($row['items'] as $item): ?><div class="review-muted mt-1"><?= htmlspecialchars((string) ($item['part_number_snapshot'] ?? 'Product'), ENT_QUOTES, 'UTF-8') ?> · reserved <?= (int) $item['qty_reserved'] ?> · fulfilled <?= (int) $item['qty_fulfilled'] ?> · released <?= (int) $item['qty_released'] ?> · canceled <?= (int) $item['qty_canceled'] ?> · remaining <?= (int) $item['qty_remaining'] ?></div><?php endforeach; ?></details>
                            </td>
                            <td><span class="review-id">#<?= (int) $row['reservation_id'] ?></span><br><span class="review-pill">Held</span></td>
                            <td class="text-nowrap"><?= htmlspecialchars((string) $row['reservation_created_at'], ENT_QUOTES, 'UTF-8') ?><br><span class="review-muted">Order: <?= htmlspecialchars((string) $row['order_created_at'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="text-nowrap"><?= (int) $row['waiting_minutes'] ?> min</td>
                            <td class="text-nowrap"><?= number_format((float) ($row['original_total'] ?? 0)) ?></td>
                            <td><span class="review-pill <?= $paymentPresentation[1] ?>"><?= htmlspecialchars($paymentPresentation[0], ENT_QUOTES, 'UTF-8') ?></span><br><span class="review-muted"><?= htmlspecialchars((string) ($row['payment_attempt_state'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td><?= (int) $row['reserved_qty'] ?></td><td><?= (int) $row['remaining_qty'] ?></td>
                            <td><?= htmlspecialchars((string) ($row['last_event_type'] ?? 'None'), ENT_QUOTES, 'UTF-8') ?><br><span class="review-muted"><?= htmlspecialchars((string) ($row['last_event_at'] ?? 'No event'), ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td><span class="review-muted"><?= htmlspecialchars((string) ($row['last_payment_check_at'] ?? $row['last_reconciled_at'] ?? 'No check recorded'), ENT_QUOTES, 'UTF-8') ?></span><br>
                                <small class="text-danger"><?= htmlspecialchars((string) ($row['last_payment_error'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small></td>
                            <td>
                                <details class="review-action">
                                    <summary>Review release</summary>
                                    <form method="post" action="?page=store_reservations" class="mt-2" onsubmit="return confirm('Payment will be checked again. If uncertain, release is recorded as a manual override and a late payment may create a conflict. Continue?')">
                                        <?= generate_csrf_token() ?>
                                        <input type="hidden" name="reservation_id" value="<?= (int) $row['reservation_id'] ?>">
                                        <input type="hidden" name="external_order_id" value="<?= (int) $row['external_order_id'] ?>">
                                        <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars(bin2hex(random_bytes(16)), ENT_QUOTES, 'UTF-8') ?>">
                                        <textarea class="form-control form-control-sm mb-2" name="reason" minlength="10" maxlength="2000" required placeholder="Reason and evidence"></textarea>
                                        <button class="btn btn-sm btn-danger" type="submit">Release reservation</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <?php if ($reservations): ?>
        <p class="review-note small">Payment is checked through ShirazChip before release. An uncertain result requires an authorized override and a reason. A late successful payment creates a conflict and blocks fulfillment.</p>
    <?php endif; ?>
    <section class="review-panel">
        <div class="review-panel-title">
            <h3 class="h5 mb-1">Payment and reservation conflicts</h3>
            <div class="review-muted">Fulfillment is blocked until payment evidence and the resolution are reviewed and recorded.</div>
        </div>
        <?php if (!$conflicts): ?>
            <div class="review-empty">No conflicts recorded.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover review-table">
                    <thead><tr><th>Order</th><th>Reservation</th><th>State</th><th>Amount</th><th>Reason / Last error</th><th>Action</th></tr></thead>
                    <tbody><?php foreach ($conflicts as $conflict): ?><tr>
                        <td><span class="review-id"><?= htmlspecialchars((string) ($conflict['order_number'] ?: $conflict['external_order_id']), ENT_QUOTES, 'UTF-8') ?></span><br><span class="review-muted"><?= htmlspecialchars((string) ($conflict['customer_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= $conflict['reservation_id'] ? '#' . (int) $conflict['reservation_id'] : 'Unknown' ?></td>
                        <td><span class="review-pill review-danger"><?= htmlspecialchars((string) ($conflict['reservation_state'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= number_format((float) ($conflict['original_total'] ?? 0)) ?></td>
                        <td><?= htmlspecialchars((string) ($conflict['last_sync_error'] ?? $conflict['release_reason'] ?? 'Manual review required'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?php if ($conflict['reservation_id']): ?>
                            <details class="review-action">
                                <summary>Review conflict</summary>
                                <form method="post" action="?page=store_reservations" class="mt-2" onsubmit="return confirm('Only after reviewing verified payment evidence and recording a reason may an active or replacement reservation be used. If stock is unavailable, the case remains for refund review. Continue?')">
                                    <?= generate_csrf_token() ?>
                                    <input type="hidden" name="action" value="resolve_paid">
                                    <input type="hidden" name="reservation_id" value="<?= (int) $conflict['reservation_id'] ?>">
                                    <input type="hidden" name="external_order_id" value="<?= (int) $conflict['external_order_id'] ?>">
                                    <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars(bin2hex(random_bytes(16)), ENT_QUOTES, 'UTF-8') ?>">
                                    <textarea class="form-control form-control-sm mb-2" name="reason" minlength="10" maxlength="2000" required placeholder="Payment evidence and reason"></textarea>
                                    <button class="btn btn-sm btn-warning" type="submit">Verify and reserve stock</button>
                                </form>
                            </details>
                        <?php endif; ?></td>
                    </tr><?php endforeach; ?></tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
<script>
    document.querySelectorAll('.reservation-help-trigger').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            Swal.fire({
                icon: 'info',
                title: 'راهنمای رزروهای حل‌نشده',
                html: '<div class="reservation-help-copy" dir="rtl">' +
                    '<p>این صفحه برای مشاهده و پیگیری رزروهایی است که هنوز تعیین‌تکلیف نشده‌اند یا وضعیت پرداخت آن‌ها نامشخص است.</p>' +
                    '<p>رزرو سفارش پرداخت‌شده را فقط به‌دلیل قدیمی بودن یا باقی‌ماندن در این فهرست آزاد نکنید. اگر نتیجه پرداخت نامشخص است، پیش از هر تصمیم شواهد پرداخت را بررسی کنید.</p>' +
                    '<p>آزادسازی دستی فقط در چارچوب دسترسی مجاز، پس از بررسی لازم و همراه با ثبت دلیل انجام می‌شود.</p>' +
                    '<div class="reservation-help-warning">آزادسازی رزرو به معنی بازپرداخت وجه نیست. بازپرداخت باید جداگانه و از مسیر مالی مجاز انجام و ثبت شود.</div>' +
                    '</div>',
                confirmButtonText: 'متوجه شدم',
                buttonsStyling: false,
                showCloseButton: true,
                customClass: {
                    popup: 'reservation-help-popup',
                    title: 'reservation-help-title',
                    htmlContainer: 'reservation-help-content',
                    confirmButton: 'reservation-help-confirm'
                }
            });
        });
    });
</script>
