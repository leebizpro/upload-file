<?php
/**
 * Retroactive recompute for the wholesale deposit-return fix (DBP-10514).
 *
 * Reopens invoices that were previously auto-closed by deposit returns / bottle
 * credits / adjustments on wholesale accounts. It recomputes each account with
 * func_pay_invoices(): with the fix active, non-payment credit no longer covers an
 * invoice, so invoices only "paid" by deposits reopen while invoices covered by real
 * payments (I/O, oldest-first) stay paid. Deposit/credit rows are NOT deleted.
 *
 * SAFE BY DEFAULT: dry-run wraps each account in a transaction and ROLLS BACK, so it
 * only REPORTS what would reopen and changes nothing. --apply persists, and first
 * backs up the current paid flags to a timestamped table so a run is reversible.
 *
 * MODES:
 *   (default)  APPLY-FIX  — forces the fix ON ($prefix) and recomputes, so deposit
 *                           returns/credits stop auto-closing invoices on WH accounts.
 *   --revert   REVERT     — forces the fix OFF (empty prefix) and recomputes, so returns
 *                           pool with real payments again (original FIFO) and the
 *                           net-of-returns invoices RE-CLOSE. Use this to put accounts
 *                           back after the config flag has been blanked on prod.
 *
 *   DRY-RUN revert one account (by customer #):
 *     vagrant ssh -c "cd /var/www/html && php scripts/reapply_wholesale_invoice_matching.php --revert --customer_id=1016310"
 *   DRY-RUN revert one account (by login):   ... --revert --login=SOMELOGIN
 *   DRY-RUN revert all WH accounts:          ... --revert
 *   APPLY THE REVERT FOR REAL:               ... --revert --apply
 *   Custom membership prefix (targeting):    ... --revert --prefix=WH
 */
define('AREA_TYPE', 'A');
require_once dirname(__DIR__) . "/top.inc.php";
require_once $dbp_dir . "/config.php";

$opts     = getopt('', ['apply', 'revert', 'login:', 'customer_id:', 'prefix:']);
$APPLY    = isset($opts['apply']);
$REVERT   = isset($opts['revert']);
$PREFIX   = isset($opts['prefix'])      ? $opts['prefix']      : 'WH';
$ONELOGIN = isset($opts['login'])       ? $opts['login']       : null;
$CUSTID   = isset($opts['customer_id']) ? (int)$opts['customer_id'] : null;

// Force the fix state for this recompute regardless of the (possibly cached) DB config.
//   --revert : OFF — returns pool with real payments again (original FIFO) -> invoices re-close.
//   default  : ON  — only real payments (I/O) auto-close invoices on WH accounts.
// $PREFIX is still used below to SELECT which accounts to recompute in both modes.
global $config;
$config['deposit_no_autoapply_membership'] = $REVERT ? '' : $PREFIX;

// Resolve target account(s).
if ($CUSTID !== null) {
    $login = db_query_builder()->select('login')->from('customers')
        ->where('customer_id = :cid AND usertype = :ut')
        ->setParameter('cid', $CUSTID)->setParameter('ut', 'C')->fetchCell();
    if (!$login) { fwrite(STDERR, "No customer with customer_id=$CUSTID\n"); exit(1); }
    $logins = [$login];
} elseif ($ONELOGIN !== null) {
    $logins = [$ONELOGIN];
} else {
    $logins = db_query_builder()->select('login')->from('customers')
        ->where('usertype = :ut AND membership LIKE :pfx')
        ->setParameter('ut', 'C')->setParameter('pfx', $PREFIX . '%')->fetchColumn();
}

echo ($APPLY ? "APPLY" : "DRY-RUN")
    . ($REVERT ? "  |  mode=REVERT (fix OFF, re-close)" : "  |  mode=APPLY-FIX (fix ON)")
    . "  |  prefix='$PREFIX'  |  " . count($logins) . " account(s)\n\n";

function paid_invoice_ids($login) {
    return db_query_builder()->select('payment_orderid')->from('payments')
        ->where("payment_login = :l AND payment_type = 'U' AND payment_paid = 'Y'")
        ->setParameter('l', $login)->fetchColumn();
}

$backupTable = null;
if ($APPLY) {
    $backupTable = 'dbp_payments_paid_bak_' . date('Ymd_His');
    db_query("CREATE TABLE `$backupTable` (payment_id INT PRIMARY KEY, payment_login VARCHAR(255), payment_paid CHAR(1))");
    echo "Backup table created: $backupTable\n";
    echo "  Undo with: UPDATE dbp_payments p JOIN `$backupTable` b ON p.payment_id=b.payment_id SET p.payment_paid=b.payment_paid;\n\n";
}

$totalReopened = 0;
$totalNowPaid  = 0;
$accountsChanged = 0;
foreach ($logins as $login) {
    $before = paid_invoice_ids($login);

    if ($APPLY) {
        db_query("INSERT INTO `$backupTable` (payment_id, payment_login, payment_paid)
                  SELECT payment_id, payment_login, payment_paid FROM dbp_payments
                  WHERE payment_login = '" . db_escape($login) . "'");
        func_pay_invoices($login);
        $after = paid_invoice_ids($login);
    } else {
        db_query("START TRANSACTION");
        func_pay_invoices($login);
        $after = paid_invoice_ids($login);
        db_query("ROLLBACK");
    }

    $reopened = array_values(array_diff($before, $after)); // paid -> open
    $nowPaid  = array_values(array_diff($after, $before)); // open -> paid
    if ($reopened || $nowPaid) {
        $accountsChanged++;
        printf("  %-24s  reopened: %2d   re-closed: %2d\n", $login, count($reopened), count($nowPaid));
        if ($reopened) echo "      reopened invoices:  " . implode(', ', $reopened) . "\n";
        if ($nowPaid)  echo "      re-closed invoices: " . implode(', ', $nowPaid) . "\n";
    }
    $totalReopened += count($reopened);
    $totalNowPaid  += count($nowPaid);
}

if ($REVERT) {
    echo "\n" . ($APPLY ? "APPLIED" : "DRY-RUN (nothing persisted)") . ": "
        . "$totalNowPaid invoice(s) " . ($APPLY ? "re-closed" : "would re-close")
        . " across $accountsChanged of " . count($logins) . " account(s)"
        . ($totalReopened ? " (plus $totalReopened unexpected reopen(s) — investigate before --apply)" : "") . ".\n";
} else {
    echo "\n" . ($APPLY ? "APPLIED" : "DRY-RUN (nothing persisted)") . ": "
        . "$totalReopened invoice(s) " . ($APPLY ? "reopened" : "would reopen")
        . " across $accountsChanged of " . count($logins) . " account(s).\n";
}
if (!$APPLY) echo "Re-run with --apply to persist (a reversible backup table is created first).\n";
echo "NOTE: rewrites payment_paid only; deposit/credit rows are untouched; does not prune dbp_payments_pay_log.\n";
