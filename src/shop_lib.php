<?php
declare(strict_types=1);

function shop_move_item(
    PDO $db,
    int $listId,
    int $storeId,
    int $lineId,
    string $destination,
    string $newSectionName,
    bool $createItem,
    bool $useExisting
): void {
    $db->beginTransaction();
    try {
        if (db_row($db, 'SELECT id FROM stores WHERE id = ?', [$storeId]) === null) {
            throw new DomainException('Store not found.');
        }
        $line = db_row($db,
            "SELECT sli.item_id, sli.name_text FROM shopping_list_items sli
             JOIN shopping_lists sl ON sl.id = sli.list_id
             WHERE sli.id = ? AND sli.list_id = ? AND sl.status <> 'done'
               AND sli.state IN ('needed', 'in_cart') FOR UPDATE",
            [$lineId, $listId]);
        if ($line === null) {
            throw new DomainException('Shopping item not found. Reload and try again.');
        }

        $itemId = $line['item_id'] !== null ? (int)$line['item_id'] : null;
        if ($itemId === null && $destination !== 'unplaced') {
            if (!$createItem) {
                throw new DomainException('Confirm adding this item to the catalog first.');
            }
            $name = trim((string)$line['name_text']);
            if ($name === '' || mb_strlen($name, 'UTF-8') > 100) {
                throw new DomainException('The item name must be between 1 and 100 characters.');
            }
            $existing = db_row($db, 'SELECT id FROM items WHERE name = ?', [$name]);
            if ($existing !== null && !$useExisting) {
                throw new DomainException('existing_item');
            }
            if ($existing !== null) {
                $itemId = (int)$existing['id'];
            } else {
                db_exec($db, 'INSERT INTO items (name, active) VALUES (?, 1)', [$name]);
                $itemId = (int)$db->lastInsertId();
            }
            db_exec($db,
                'UPDATE shopping_list_items SET item_id = ?, name_text = NULL WHERE id = ? AND list_id = ?',
                [$itemId, $lineId, $listId]);
        }

        if ($destination === 'unplaced') {
            if ($itemId !== null) {
                db_exec($db, 'DELETE FROM item_placements WHERE store_id = ? AND item_id = ?', [$storeId, $itemId]);
            }
        } else {
            if ($destination === 'new') {
                $name = trim($newSectionName);
                if ($name === '' || mb_strlen($name, 'UTF-8') > 80) {
                    throw new DomainException('The location name must be between 1 and 80 characters.');
                }
                if (db_row($db, 'SELECT id FROM store_sections WHERE store_id = ? AND name = ?', [$storeId, $name]) !== null) {
                    throw new DomainException('That location already exists in this store.');
                }
                $max = (int)db_val($db, 'SELECT COALESCE(MAX(sort_order), 0) FROM store_sections WHERE store_id = ?', [$storeId]);
                db_exec($db, 'INSERT INTO store_sections (store_id, name, sort_order) VALUES (?, ?, ?)',
                    [$storeId, $name, $max + 1]);
                $sectionId = (int)$db->lastInsertId();
            } else {
                if (!ctype_digit($destination) || (int)$destination < 1
                    || db_row($db, 'SELECT id FROM store_sections WHERE id = ? AND store_id = ?',
                        [(int)$destination, $storeId]) === null) {
                    throw new DomainException('Location not found in this store.');
                }
                $sectionId = (int)$destination;
            }
            db_exec($db,
                'INSERT INTO item_placements (store_id, item_id, section_id) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE section_id = VALUES(section_id)',
                [$storeId, $itemId, $sectionId]);
        }
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
}
