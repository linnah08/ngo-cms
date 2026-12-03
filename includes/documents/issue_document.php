<?php
/**
 * Issue (or regenerate) one document for an order: take its number, build the
 * PDF, write it and record it in `documents`. Shared by admin/generate-document.php
 * (the buttons on the order page) and partial refunds, which issue their own
 * credit note.
 *
 * Checking whether the document type applies to the order stays with the caller;
 * this only does the issuing. A regenerated document keeps its number — a new
 * one would leave a gap in the legal numbering.
 */

require_once dirname(__DIR__) . '/document_numbers.php';

/** A plain-language reason the document could not be issued, safe to show the admin. */
final class DocumentIssueError extends RuntimeException {}

/**
 * @param int   $refund_id 0 for the order's own document; a refund's id for the credit note of that refund
 * @param array $extra     extra fields for the generator's $document (e.g. 'refund', 'already_credited')
 * @return array{id: int, formatted_number: string, filepath: string, filename: string}
 * @throws DocumentIssueError
 */
function document_issue(PDO $pdo, array $order, array $items, string $doc_type, int $refund_id = 0, array $extra = []): array
{
    $generators = [
        'invoice'       => 'InvoiceGenerator',
        'receipt'       => 'ReceiptGenerator',
        'donation_cert' => 'DonationCertGenerator',
        'credit_note'   => 'CreditNoteGenerator',
    ];
    $type_dirs = [
        'invoice'       => 'invoices',
        'receipt'       => 'receipts',
        'donation_cert' => 'donation_certs',
        'credit_note'   => 'credit_notes',
    ];
    if (!isset($generators[$doc_type])) {
        throw new DocumentIssueError('Невалиден вид документ.');
    }
    $order_id = (int) $order['id'];

    // For credit notes, the invoice they correct
    $source_doc = null;
    if ($doc_type === 'credit_note') {
        $src = $pdo->prepare("SELECT * FROM documents WHERE order_id = ? AND type = 'invoice' AND refund_id = 0");
        $src->execute([$order_id]);
        $source_doc = $src->fetch() ?: null;
        if (!$source_doc) {
            throw new DocumentIssueError('Не е намерена фактура за това кредитно известие.');
        }
    }

    $existing_stmt = $pdo->prepare('SELECT * FROM documents WHERE order_id = ? AND type = ? AND refund_id = ?');
    $existing_stmt->execute([$order_id, $doc_type, $refund_id]);
    $existing = $existing_stmt->fetch() ?: null;

    // credit_note shares the invoice sequence (Bulgarian accounting rules)
    $sequence_type = ($doc_type === 'credit_note') ? 'invoice' : $doc_type;
    $pad           = ($doc_type === 'donation_cert') ? 5 : 10;

    // The issue date printed on the document. A regenerated document keeps the
    // date it was first issued (with its number); a new one is issued today — never
    // on the order's date, which for a late document would put a later number
    // before earlier-dated ones.
    $issued_at = date('Y-m-d H:i:s');
    if ($existing && (int) $existing['number'] > 0) {
        if (!empty($existing['generated_at'])) $issued_at = (string) $existing['generated_at'];
        $doc_number    = (int) $existing['number'];
        $doc_formatted = (string) ($existing['formatted_number'] ?: str_pad((string) $doc_number, $pad, '0', STR_PAD_LEFT));
    } else {
        try {
            // Named, so a retry after a failed PDF gets the same number from a shared
            // counter. Not for certificates: an unsigned one can be deleted and issued anew.
            $ref = $doc_type === 'donation_cert' ? ''
                 : trim(($order['order_number'] ?? ('order ' . $order_id)) . ' ' . $doc_type . ($refund_id > 0 ? ' refund ' . $refund_id : ''));
            $doc_number = document_sequence_next($pdo, $sequence_type, $ref);
        } catch (Throwable $e) {
            _om_log('ERROR', 'document_issue: sequence error: ' . $e->getMessage());
            throw new DocumentIssueError($e instanceof RuntimeException ? $e->getMessage() : 'Грешка при генериране на номер на документ.');
        }
        $doc_formatted = str_pad((string) $doc_number, $pad, '0', STR_PAD_LEFT);
    }

    $year     = date('Y', strtotime($order['created_at']));
    $root     = $_SERVER['DOCUMENT_ROOT'];
    $dir      = $root . '/documents/' . $type_dirs[$doc_type] . '/' . $year;
    $filename = $doc_formatted . '_' . preg_replace('/[^a-z0-9_-]/i', '', $order['order_number']) . '.pdf';
    $filepath = $dir . '/' . $filename;
    $rel_path = 'documents/' . $type_dirs[$doc_type] . '/' . $year . '/' . $filename;

    // nosemgrep: tainted-filename — doc_type whitelisted; year from date(); number is a padded sequence; order_number cleaned to [a-z0-9_-]
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        // nosemgrep: tainted-sql-string — log line, not SQL
        _om_log('ERROR', "document_issue: cannot create directory {$dir}");
        throw new DocumentIssueError('Грешка: не може да се създаде директория за документи. Проверете правата на файловата система.');
    }

    require_once $root . '/includes/documents/DocumentGenerator.php';
    require_once $root . '/includes/documents/' . $generators[$doc_type] . '.php';
    $gen_class = $generators[$doc_type];

    $document = $extra + [
        'number'           => $doc_number,
        'formatted_number' => $doc_formatted,
        'type'             => $doc_type,
        'issued_at'        => $issued_at,
    ];
    if ($source_doc) {
        $document['source_formatted_number'] = $source_doc['formatted_number'];
        $document['source_date']             = substr($source_doc['generated_at'], 0, 10);
    }

    try {
        // nosemgrep: tainted-object-instantiation — class from the fixed $generators map, doc_type whitelisted
        $generator = new $gen_class();
        $pdf_bytes = $generator->generate($order, $items, $document);
    } catch (Throwable $e) {
        _om_log('ERROR', 'document_issue: PDF generation failed: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        throw new DocumentIssueError('Грешка при генериране на PDF. Вижте server log за детайли.');
    }

    // nosemgrep: tainted-filename — see above
    $written = file_put_contents($filepath, $pdf_bytes);
    if ($written === false || $written === 0) {
        _om_log('ERROR', "document_issue: file_put_contents failed for {$filepath}");
        throw new DocumentIssueError('Грешка: PDF е генериран, но не може да бъде записан на диска. Проверете правата на файловата система.');
    }

    try {
        if ($existing) {
            $pdo->prepare('UPDATE documents SET number = ?, formatted_number = ?, file_path = ?, generated_at = ?, signed_at = NULL, signed_by = NULL, emailed_at = NULL WHERE id = ?')
                ->execute([$doc_number, $doc_formatted, $rel_path, $issued_at, $existing['id']]);
            $doc_id = (int) $existing['id'];
        } else {
            $pdo->prepare('INSERT INTO documents (order_id, type, refund_id, number, formatted_number, file_path, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$order_id, $doc_type, $refund_id, $doc_number, $doc_formatted, $rel_path, $issued_at]);
            $doc_id = (int) $pdo->lastInsertId();
        }
    } catch (Throwable $e) {
        _om_log('ERROR', 'document_issue: DB upsert failed after PDF written: ' . $e->getMessage());
        throw new DocumentIssueError('PDF е записан, но грешка при обновяване на базата данни.');
    }

    return ['id' => $doc_id, 'formatted_number' => $doc_formatted, 'filepath' => $filepath, 'filename' => $filename];
}

/**
 * Credit notes already issued for this order's partial refunds — what a full
 * credit note on cancellation must subtract.
 *
 * @return list<array{formatted_number: string, amount_eur: float}>
 */
function document_partial_credits(PDO $pdo, int $order_id): array
{
    $stmt = $pdo->prepare("SELECT d.formatted_number, r.amount_eur
                             FROM documents d JOIN order_refunds r ON r.id = d.refund_id
                            WHERE d.order_id = ? AND d.type = 'credit_note' AND d.refund_id > 0
                            ORDER BY d.number");
    $stmt->execute([$order_id]);
    return array_map(fn($r) => ['formatted_number' => (string) $r['formatted_number'], 'amount_eur' => (float) $r['amount_eur']],
        $stmt->fetchAll(PDO::FETCH_ASSOC));
}
