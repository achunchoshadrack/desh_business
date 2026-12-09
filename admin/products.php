<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/xlsx_reader.php';

$pageTitle = 'Product Management';

$message = '';
$error = '';
$importErrors = [];
$categoryImportErrors = [];

// Ensure categories table exists
$pdo->exec("CREATE TABLE IF NOT EXISTS categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) UNIQUE NOT NULL)");
$categoryColumns = $pdo->query('SHOW COLUMNS FROM categories')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('picture', $categoryColumns, true)) {
    $pdo->exec('ALTER TABLE categories ADD COLUMN picture VARCHAR(255) NULL');
}
if (!in_array('status', $categoryColumns, true)) {
    $pdo->exec("ALTER TABLE categories ADD COLUMN status ENUM('active', 'inactive') NOT NULL DEFAULT 'active'");
}
$productColumns = $pdo->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('supplier_id', $productColumns, true)) {
    $pdo->exec('ALTER TABLE products ADD COLUMN supplier_id INT NULL');
}
if (!in_array('picture', $productColumns, true)) {
    $pdo->exec('ALTER TABLE products ADD COLUMN picture VARCHAR(255) NULL');
}
if (!in_array('status', $productColumns, true)) {
    $pdo->exec("ALTER TABLE products ADD COLUMN status ENUM('active', 'inactive') NOT NULL DEFAULT 'active'");
}

$suppliers = $pdo->query('SELECT id, name FROM suppliers ORDER BY name')->fetchAll();
$supplierIdsByName = [];
foreach ($suppliers as $supplier) {
    $supplierIdsByName[mb_strtolower(trim($supplier['name']), 'UTF-8')] = (int) $supplier['id'];
}

function saveProductPicture(array $upload): array
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The product picture upload failed.');
    }
    if (($upload['size'] ?? 0) > 5242880) {
        throw new RuntimeException('Product pictures must be no larger than 5 MB.');
    }

    $imageInfo = getimagesize($upload['tmp_name']);
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $allowedImageTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp'
    ];
    if (!$imageInfo || !isset($allowedImageTypes[$mimeType])) {
        throw new RuntimeException('Upload a valid JPG, PNG, GIF, or WEBP product picture.');
    }

    $uploadDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('Could not create the product picture upload directory.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $allowedImageTypes[$mimeType];
    $targetPath = $uploadDirectory . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($upload['tmp_name'], $targetPath)) {
        throw new RuntimeException('Could not save the product picture.');
    }

    return ['uploads/products/' . $fileName, $targetPath];
}

function getImportedProductPicturePath(string $picturePath): ?string
{
    if ($picturePath === '') {
        return null;
    }
    if (strpos($picturePath, 'uploads/products/') !== 0 || strpos($picturePath, '..') !== false) {
        throw new RuntimeException('Picture cells must use an existing path under uploads/products/.');
    }

    $productUploadDirectory = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products');
    $resolvedPath = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $picturePath));
    if (!$productUploadDirectory || !$resolvedPath ||
        strpos($resolvedPath, $productUploadDirectory . DIRECTORY_SEPARATOR) !== 0 ||
        !getimagesize($resolvedPath)) {
        throw new RuntimeException('A picture path in the Excel file does not point to a valid uploaded product image.');
    }

    return $picturePath;
}

function getIndexedUpload(string $field, int $index): array
{
    if (!isset($_FILES[$field]) || !isset($_FILES[$field]['name'][$index])) {
        return ['error' => UPLOAD_ERR_NO_FILE];
    }

    return [
        'name' => $_FILES[$field]['name'][$index],
        'type' => $_FILES[$field]['type'][$index],
        'tmp_name' => $_FILES[$field]['tmp_name'][$index],
        'error' => $_FILES[$field]['error'][$index],
        'size' => $_FILES[$field]['size'][$index]
    ];
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['import_categories'])) {
        $upload = $_FILES['categories_excel'] ?? null;
        if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
            $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
            $error = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The Excel file exceeds the upload size limit.'
                : 'Select a valid .xlsx Excel file to import categories.';
        } elseif (strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'xlsx' || $upload['size'] > 2097152) {
            $error = 'Choose an .xlsx Excel workbook no larger than 2 MB.';
        } else {
            try {
                $rows = readFirstXlsxSheet($upload['tmp_name']);
                if (!$rows) {
                    throw new RuntimeException('The Excel worksheet is empty.');
                }

                $firstHeader = strtolower(preg_replace('/[^a-z0-9]/', '', trim((string) ($rows[0][0] ?? ''))));
                if (!in_array($firstHeader, ['category', 'categories', 'name'], true)) {
                    throw new RuntimeException('The first column header must be Category or Name.');
                }

                $insertCategory = $pdo->prepare('INSERT IGNORE INTO categories (name) VALUES (?)');
                $importedCount = 0;
                $duplicateCount = 0;
                $pdo->beginTransaction();
                foreach (array_slice($rows, 1, null, true) as $rowNumber => $row) {
                    $categoryName = trim((string) ($row[0] ?? ''));
                    if ($categoryName === '') {
                        continue;
                    }
                    if (mb_strlen($categoryName, 'UTF-8') > 100) {
                        $categoryImportErrors[] = 'Row ' . ($rowNumber + 1) . ': category names cannot exceed 100 characters.';
                        continue;
                    }

                    $insertCategory->execute([$categoryName]);
                    if ($insertCategory->rowCount() > 0) {
                        $importedCount++;
                    } else {
                        $duplicateCount++;
                    }
                }
                $pdo->commit();

                if ($importedCount > 0) {
                    $message = $importedCount . ' categor' . ($importedCount === 1 ? 'y' : 'ies') . ' imported successfully.';
                } elseif ($duplicateCount > 0) {
                    $message = 'No new categories were added; all valid categories already exist.';
                } else {
                    $error = 'No categories were imported. Check the first worksheet and its Category column.';
                }
                if ($duplicateCount > 0 && $importedCount > 0) {
                    $message .= ' ' . $duplicateCount . ' duplicate categor' . ($duplicateCount === 1 ? 'y was' : 'ies were') . ' skipped.';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Category import failed: ' . $exception->getMessage();
            }
        }
    } elseif (isset($_POST['import_products'])) {
        $upload = $_FILES['products_excel'] ?? null;
        if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
            $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
            $error = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The Excel file exceeds the upload size limit.'
                : 'Select a valid .xlsx Excel file to import.';
        } elseif (strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'xlsx' || $upload['size'] > 2097152) {
            $error = 'Choose an .xlsx Excel workbook no larger than 2 MB.';
        } else {
            try {
                $rows = readFirstXlsxSheet($upload['tmp_name']);
                if (!$rows) {
                    throw new RuntimeException('The Excel worksheet is empty.');
                }

                $headers = [];
                foreach ($rows[0] as $index => $header) {
                    $headers[$index] = strtolower(preg_replace('/[^a-z0-9]/', '', trim((string) $header)));
                }
                $columnAliases = [
                    'name' => ['name', 'product', 'productname'],
                    'description' => ['description'],
                    'price' => ['price', 'sellingprice'],
                    'category' => ['category'],
                    'quality' => ['quality'],
                    'minimum_selling_price' => ['minimumsellingprice', 'minprice'],
                    'supplier' => ['supplier', 'suppliername'],
                    'picture' => ['picture', 'image'],
                    'status' => ['status']
                ];
                $columns = [];
                foreach ($columnAliases as $field => $aliases) {
                    foreach ($headers as $index => $header) {
                        if (in_array($header, $aliases, true)) {
                            $columns[$field] = $index;
                            break;
                        }
                    }
                }
                if (!isset($columns['name'], $columns['price'])) {
                    throw new RuntimeException('The first row must include Name and Price column headers.');
                }
                $insertProduct = $pdo->prepare("
                    INSERT INTO products
                        (name, description, price, category, quality, minimum_selling_price, supplier_id, picture, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $successCount = 0;
                $pdo->beginTransaction();
                foreach (array_slice($rows, 1, null, true) as $rowNumber => $row) {
                    $value = static function (string $field) use ($columns, $row): string {
                        return isset($columns[$field]) ? trim((string) ($row[$columns[$field]] ?? '')) : '';
                    };
                    $name = $value('name');
                    $priceValue = $value('price');
                    $minimumPriceValue = $value('minimum_selling_price');
                    $supplierName = $value('supplier');
                    $status = strtolower($value('status') ?: 'active');
                    if ($name === '' && $priceValue === '') {
                        continue;
                    }

                    if ($name === '' || !is_numeric($priceValue) || (float) $priceValue <= 0 ||
                        ($minimumPriceValue !== '' && (!is_numeric($minimumPriceValue) || (float) $minimumPriceValue < 0)) ||
                        !in_array($status, ['active', 'inactive'], true)) {
                        $importErrors[] = 'Row ' . ($rowNumber + 1) . ': check product name, price, minimum price, and status (active or inactive).';
                        continue;
                    }

                    if (mb_strlen($name, 'UTF-8') > 100 || mb_strlen($value('category'), 'UTF-8') > 50 ||
                        mb_strlen($value('quality') ?: 'good', 'UTF-8') > 100) {
                        $importErrors[] = 'Row ' . ($rowNumber + 1) . ': name, category, or quality exceeds the allowed length.';
                        continue;
                    }

                    $supplierId = null;
                    if ($supplierName !== '') {
                        $supplierId = $supplierIdsByName[mb_strtolower($supplierName, 'UTF-8')] ?? null;
                        if ($supplierId === null) {
                            $importErrors[] = 'Row ' . ($rowNumber + 1) . ': supplier "' . $supplierName . '" was not found.';
                            continue;
                        }
                    }

                    try {
                        $picturePath = getImportedProductPicturePath($value('picture'));
                    } catch (RuntimeException $exception) {
                        $importErrors[] = 'Row ' . ($rowNumber + 1) . ': ' . $exception->getMessage();
                        continue;
                    }

                    $insertProduct->execute([
                        $name,
                        $value('description'),
                        (float) $priceValue,
                        $value('category'),
                        $value('quality') ?: 'good',
                        $minimumPriceValue === '' ? 0 : (float) $minimumPriceValue,
                        $supplierId,
                        $picturePath,
                        $status
                    ]);
                    $successCount++;
                }
                $pdo->commit();

                if ($successCount > 0) {
                    $message = $successCount . ' product(s) imported successfully.';
                } else {
                    $error = 'No products were imported. Check the worksheet rows and column headers.';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Product import failed: ' . $exception->getMessage();
            }
        }
    } elseif (isset($_POST['add_products'])) {
        $names = $_POST['names'] ?? [];
        $descriptions = $_POST['descriptions'] ?? [];
        $prices = $_POST['prices'] ?? [];
        $categories = $_POST['categories'] ?? [];
        $qualities = $_POST['qualities'] ?? [];
        $minPrices = $_POST['min_prices'] ?? [];
        $supplierIds = $_POST['supplier_ids'] ?? [];
        $statuses = $_POST['statuses'] ?? [];

        $successCount = 0;
        $errors = [];

        for ($i = 0; $i < count($names); $i++) {
            $name = trim($names[$i]);
            $description = trim($descriptions[$i]);
            $price = floatval($prices[$i]);
            $category = trim($categories[$i]);
            $quality = $qualities[$i] ?? 'good';
            $minimum_selling_price = floatval($minPrices[$i] ?? 0);
            $supplierId = ($supplierIds[$i] ?? '') !== '' ? filter_var($supplierIds[$i], FILTER_VALIDATE_INT) : null;
            $status = $statuses[$i] ?? 'active';

            if ($name && mb_strlen($name, 'UTF-8') <= 100 && $price > 0 &&
                $minimum_selling_price >= 0 && mb_strlen($category, 'UTF-8') <= 50 &&
                mb_strlen($quality, 'UTF-8') <= 100 &&
                ($supplierId === null || in_array((int) $supplierId, array_column($suppliers, 'id'))) &&
                in_array($status, ['active', 'inactive'], true)) {
                $savedPicturePath = null;
                try {
                    [$picturePath, $savedPicturePath] = saveProductPicture(getIndexedUpload('pictures', $i));
                    $stmt = $pdo->prepare("
                        INSERT INTO products
                            (name, description, price, category, quality, minimum_selling_price, supplier_id, picture, status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $name,
                        $description,
                        $price,
                        $category,
                        $quality,
                        $minimum_selling_price,
                        $supplierId,
                        $picturePath,
                        $status
                    ]);
                    $successCount++;
                } catch (Throwable $exception) {
                    if ($savedPicturePath && is_file($savedPicturePath)) {
                        unlink($savedPicturePath);
                    }
                    $errors[] = "Error adding product '$name': " . $exception->getMessage();
                }
            } else {
                $errors[] = "Invalid data for product: $name (check name, price, category, supplier, quality, minimum price, and status).";
            }
        }

        if ($successCount > 0) {
            $message = "$successCount product(s) added successfully!";
            if (!empty($errors)) {
                $message .= " Some products had errors: " . implode(", ", $errors);
            }
        } else {
            $error = "No products were added. Errors: " . implode(", ", $errors);
        }
    } elseif (isset($_POST['edit_product'])) {
        $id = intval($_POST['id']);
        $name = trim($_POST['name']);
        $description = trim($_POST['description']);
        $price = floatval($_POST['price']);
        $category = trim($_POST['category']);
        $quality = $_POST['quality'];
        $minimum_selling_price = floatval($_POST['minimum_selling_price']);
        $supplierId = ($_POST['supplier_id'] ?? '') !== '' ? filter_var($_POST['supplier_id'], FILTER_VALIDATE_INT) : null;
        $status = $_POST['status'] ?? '';

        if ($id > 0 && $name !== '' && mb_strlen($name, 'UTF-8') <= 100 && $price > 0 &&
            mb_strlen($category, 'UTF-8') <= 50 && mb_strlen($quality, 'UTF-8') <= 100 &&
            $minimum_selling_price >= 0 &&
            ($supplierId === null || in_array((int) $supplierId, array_column($suppliers, 'id'))) &&
            in_array($status, ['active', 'inactive'], true)) {
            $savedPicturePath = null;
            try {
                $existingProduct = $pdo->prepare('SELECT picture FROM products WHERE id = ?');
                $existingProduct->execute([$id]);
                $existingPicture = $existingProduct->fetchColumn();
                if ($existingPicture === false) {
                    throw new RuntimeException('Product not found.');
                }

                [$newPicturePath, $savedPicturePath] = saveProductPicture($_FILES['picture'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
                $picturePath = $newPicturePath ?? $existingPicture;
                $stmt = $pdo->prepare("
                    UPDATE products
                    SET name = ?, description = ?, price = ?, category = ?, quality = ?,
                        minimum_selling_price = ?, supplier_id = ?, picture = ?, status = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $name,
                    $description,
                    $price,
                    $category,
                    $quality,
                    $minimum_selling_price,
                    $supplierId,
                    $picturePath,
                    $status,
                    $id
                ]);
                $message = 'Product updated successfully!';
            } catch (Throwable $exception) {
                if ($savedPicturePath && is_file($savedPicturePath)) {
                    unlink($savedPicturePath);
                }
                $error = 'Failed to update product: ' . $exception->getMessage();
            }
        } else {
            $error = 'Please enter valid product details, supplier, and status.';
        }
    } elseif (isset($_POST['add_stock'])) {
        $id = intval($_POST['product_id']);
        $quantity = intval($_POST['quantity']);
        $source = $_POST['source']; // 'purchase' or 'production'

        if ($quantity > 0) {
            // Add to inventory through proper channels only
            if ($source === 'purchase') {
                // This should be done through supplies.php, but allow manual addition for testing
                $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
                if ($stmt->execute([$quantity, $id])) {
                    $message = 'Stock added successfully through purchase!';
                } else {
                    $error = 'Failed to add stock.';
                }
            } elseif ($source === 'production') {
                // This should be done through production.php, but allow manual addition for testing
                $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
                if ($stmt->execute([$quantity, $id])) {
                    $message = 'Stock added successfully through production!';
                } else {
                    $error = 'Failed to add stock.';
                }
            } else {
                $error = 'Invalid stock source.';
            }
        } else {
            $error = 'Please enter a valid quantity.';
        }
    } elseif (isset($_POST['delete_product'])) {
        $id = intval($_POST['id']);
        $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
        if ($stmt->execute([$id])) {
            $message = 'Product deleted successfully!';
        } else {
            $error = 'Failed to delete product.';
        }
    } elseif (isset($_POST['create_category'])) {
        $catName = trim($_POST['category_name'] ?? '');
        $categoryStatus = $_POST['category_status'] ?? '';
        $pictureUpload = $_FILES['category_picture'] ?? null;
        if ($catName === '') {
            $error = 'Category name is required.';
        } elseif (mb_strlen($catName, 'UTF-8') > 100) {
            $error = 'Category name cannot exceed 100 characters.';
        } elseif (!in_array($categoryStatus, ['active', 'inactive'], true)) {
            $error = 'Select a valid category status.';
        } else {
            $picturePath = null;
            $savedPicturePath = null;
            try {
                if ($pictureUpload && $pictureUpload['error'] !== UPLOAD_ERR_NO_FILE) {
                    if ($pictureUpload['error'] !== UPLOAD_ERR_OK) {
                        throw new RuntimeException('The category picture upload failed.');
                    }
                    if ($pictureUpload['size'] > 5242880) {
                        throw new RuntimeException('The category picture must be no larger than 5 MB.');
                    }

                    $imageInfo = getimagesize($pictureUpload['tmp_name']);
                    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $fileInfo->file($pictureUpload['tmp_name']);
                    $allowedImageTypes = [
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png',
                        'image/gif' => 'gif',
                        'image/webp' => 'webp'
                    ];
                    if (!$imageInfo || !isset($allowedImageTypes[$mimeType])) {
                        throw new RuntimeException('Upload a valid JPG, PNG, GIF, or WEBP image.');
                    }

                    $uploadDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'categories';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                        throw new RuntimeException('Could not create the category picture upload directory.');
                    }

                    $fileName = bin2hex(random_bytes(16)) . '.' . $allowedImageTypes[$mimeType];
                    $targetPath = $uploadDirectory . DIRECTORY_SEPARATOR . $fileName;
                    if (!move_uploaded_file($pictureUpload['tmp_name'], $targetPath)) {
                        throw new RuntimeException('Could not save the category picture.');
                    }
                    $picturePath = 'uploads/categories/' . $fileName;
                    $savedPicturePath = $targetPath;
                }

                $stmt = $pdo->prepare('INSERT INTO categories (name, picture, status) VALUES (?, ?, ?)');
                $stmt->execute([$catName, $picturePath, $categoryStatus]);
                $message = 'Category created successfully!';
            } catch (Throwable $exception) {
                if ($savedPicturePath && is_file($savedPicturePath)) {
                    unlink($savedPicturePath);
                }
                $error = $exception instanceof PDOException && $exception->getCode() === '23000'
                    ? 'A category with this name already exists.'
                    : 'Failed to create category: ' . $exception->getMessage();
            }
        }
    }
}

// Get all products
$products = $pdo->query("
    SELECT p.*, s.name AS supplier_name
    FROM products p
    LEFT JOIN suppliers s ON s.id = p.supplier_id
    ORDER BY p.name
")->fetchAll();
// Get categories
$categoriesList = $pdo->query("SELECT name FROM categories ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
?>

<?php include '../includes/header.php'; ?>

<h2>Product Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>
<?php if ($importErrors): ?>
    <div class="error-message">
        <strong>Some rows were skipped:</strong>
        <ul>
            <?php foreach ($importErrors as $importError): ?>
                <li><?php echo htmlspecialchars($importError); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($categoryImportErrors): ?>
    <div class="error-message">
        <strong>Some categories were skipped:</strong>
        <ul>
            <?php foreach ($categoryImportErrors as $categoryImportError): ?>
                <li><?php echo htmlspecialchars($categoryImportError); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- Create Category Form -->
<div class="card" id="categories">
    <h3>Create Product Category</h3>
    <form method="POST" action="#categories" enctype="multipart/form-data">
        <div class="form-group">
            <label for="category_name">Category Name:</label>
            <input type="text" id="category_name" name="category_name" required>
        </div>
        <div class="form-group">
            <label for="category_picture">Picture (optional, JPG/PNG/GIF/WEBP, max 5 MB):</label>
            <input type="file" id="category_picture" name="category_picture" accept="image/jpeg,image/png,image/gif,image/webp">
        </div>
        <div class="form-group">
            <label for="category_status">Status:</label>
            <select id="category_status" name="category_status" required>
                <option value="active" selected>Active</option>
                <option value="inactive">Inactive</option>
            </select>
        </div>
        <button type="submit" name="create_category" class="btn btn-primary">Create Category</button>
    </form>
    <hr style="margin: 20px 0;">
    <h4>Import Categories from Excel</h4>
    <p>Upload an .xlsx workbook (max 2 MB). The first worksheet must have a header named <strong>Category</strong> or <strong>Name</strong>, with one category per row. Existing categories are skipped.</p>
    <form method="POST" action="#categories" enctype="multipart/form-data">
        <div class="form-group">
            <label for="categories_excel">Excel workbook (.xlsx):</label>
            <input type="file" id="categories_excel" name="categories_excel" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
        </div>
        <button type="submit" name="import_categories" class="btn btn-secondary">Import Categories</button>
    </form>
</div>

<!-- Add Products Form -->
<div class="card">
    <h3>Add New Products</h3>
    <form method="POST" action="" id="productsForm" enctype="multipart/form-data">
        <h4>Products <button type="button" onclick="addProductRow()" class="btn btn-secondary" style="font-size: 12px; padding: 5px 10px;">Add Another Product</button></h4>

        <div id="productsContainer">
            <div class="product-row" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;">
                <div style="display: flex; gap: 5px; align-items: end; flex-wrap: wrap;">
                    <div style="flex: 2; ">
                        <label>Product Name:</label>
                        <input type="text" name="names[]" required>
                    </div>

                    <div style="flex: 2; ">
                        <label>Description:</label>
                        <input type="text" name="descriptions[]" placeholder="Optional description">
                    </div>

                    <div style="flex: 2; ">
                        <label>Price (XAF):</label>
                        <input type="number" name="prices[]" step="0.01" min="0" required>
                    </div>

                    <div style="flex: 1; ">
                        <label>Category:</label>
                        <select name="categories[]">
                            <option value="">Select Category</option>
                            <?php foreach ($categoriesList as $cat): ?>
                                <option value="<?php echo htmlspecialchars($cat); ?>"><?php echo htmlspecialchars($cat); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div><br>

                    <div style="flex: 1; ">
                        <label>Quality:</label>
                        <input type="text" name="qualities[]" placeholder="e.g. Good" value="good" required>
                    </div>

                    <div style="flex: 1; ">
                        <label>Min Price (XAF):</label>
                        <input type="number" name="min_prices[]" step="0.01" min="0" placeholder="Optional"><br>
                    </div>

                    <div style="flex: 1; min-width: 160px;">
                        <label>Supplier:</label>
                        <select name="supplier_ids[]">
                            <option value="">Select Supplier</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?php echo (int) $supplier['id']; ?>"><?php echo htmlspecialchars($supplier['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div style="flex: 1; min-width: 160px;">
                        <label>Picture (optional, max 5 MB):</label>
                        <input type="file" name="pictures[]" accept="image/jpeg,image/png,image/gif,image/webp">
                    </div>

                    <div style="flex: 1; min-width: 120px;">
                        <label>Status:</label>
                        <select name="statuses[]" required>
                            <option value="active" selected>Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>

                    <div style="flex: 0;">
                        <button type="button" onclick="removeProductRow(this)" class="btn btn-danger" style="font-size: 12px; padding: 5px 10px;">Remove</button>
                    </div>
                </div>
            </div>
        </div>

        <div style="margin-top: 20px;">
            <button type="submit" name="add_products" class="btn btn-primary">Add Products</button>
            <button type="button" onclick="clearProductsForm()" class="btn btn-secondary">Clear Form</button>
        </div>
    </form>
</div>

<!-- Import Products from Excel -->
<div class="card">
    <h3>Import Products from Excel</h3>
    <p>Upload an .xlsx workbook (max 2 MB). The first worksheet must have a header row containing <strong>Name</strong> and <strong>Price</strong>. Optional columns: Description, Category, Quality, Minimum Selling Price, Supplier (supplier name), Status (active/inactive), and Picture (path to an existing image under uploads/products/). Imported products start with zero stock. The picture column accepts an uploaded-image path, not an image embedded in the workbook.</p>
    <form method="POST" action="" enctype="multipart/form-data">
        <div class="form-group">
            <label for="products_excel">Excel workbook (.xlsx, max 2 MB):</label>
            <input type="file" id="products_excel" name="products_excel" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
        </div>
        <button type="submit" name="import_products" class="btn btn-primary">Import Products</button>
    </form>
</div>

<!-- Products List -->
<div class="card">
    <h3>Existing Products</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Description</th>
                <th>Price</th>
                <th>Min Price</th>
                <th>Category</th>
                <th>Quality</th>
                <th>Supplier</th>
                <th>Picture</th>
                <th>Status</th>
                <th>Stock</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($products as $product): ?>
            <tr>
                <td><?php echo $product['id']; ?></td>
                <td><?php echo htmlspecialchars($product['name']); ?></td>
                <td><?php echo htmlspecialchars(substr($product['description'], 0, 50)); ?>...</td>
                <td><?php echo number_format($product['price'], 2); ?> XAF</td>
                <td><?php echo $product['minimum_selling_price'] > 0 ? number_format($product['minimum_selling_price'], 2) . ' XAF' : 'N/A'; ?></td>
                <td><?php echo htmlspecialchars($product['category']); ?></td>
                <td><?php echo ucfirst($product['quality'] ?? 'good'); ?></td>
                <td><?php echo htmlspecialchars($product['supplier_name'] ?? 'N/A'); ?></td>
                <td>
                    <?php if (!empty($product['picture'])): ?>
                        <img src="../<?php echo htmlspecialchars($product['picture'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>" style="width: 48px; height: 48px; object-fit: cover;">
                    <?php else: ?>
                        N/A
                    <?php endif; ?>
                </td>
                <td><?php echo htmlspecialchars(ucfirst($product['status'] ?? 'active')); ?></td>
                <td><?php echo $product['stock_quantity']; ?></td>
                <td>
                    <?php
                    $productEditData = htmlspecialchars(json_encode([
                        'id' => (int) $product['id'],
                        'name' => $product['name'],
                        'description' => $product['description'],
                        'price' => (float) $product['price'],
                        'category' => $product['category'],
                        'quality' => $product['quality'] ?? 'good',
                        'minimumPrice' => (float) $product['minimum_selling_price'],
                        'supplierId' => (int) ($product['supplier_id'] ?? 0),
                        'status' => $product['status'] ?? 'active',
                        'picture' => $product['picture'] ?? ''
                    ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                    ?>
                    <button type="button" data-product="<?php echo $productEditData; ?>" onclick="editProduct(this)" class="btn btn-secondary">Edit</button>
                    <button type="button" data-product-name="<?php echo htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8'); ?>" onclick="addStock(<?php echo (int) $product['id']; ?>, this.dataset.productName)" class="btn" style="background-color: #28a745; color: white;">Add Stock</button>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="id" value="<?php echo $product['id']; ?>">
                        <button type="submit" name="delete_product" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete this product?')">Delete</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Stock Management Notice -->
<div class="card">
    <h3>Stock Management Policy</h3>
    <div style="background-color: #f8f9fa; padding: 15px; border-radius: 5px; border-left: 4px solid #007bff;">
        <p style="margin: 0; color: #495057;"><strong>Important:</strong> Product stock can only be added through legitimate business operations:</p>
        <ul style="margin: 10px 0 0 20px; color: #495057;">
            <li><strong>Purchases:</strong> Use the Supplies section to record supplier deliveries</li>
            <li><strong>Production:</strong> Use the Production section to record manufactured goods</li>
            <li><strong>Manual Addition:</strong> Only for testing - use "Add Stock" button with proper source</li>
        </ul>
        <p style="margin: 10px 0 0 0; color: #6c757d; font-size: 14px;">
            This ensures accurate inventory tracking and proper accounting records.
        </p>
    </div>
</div>

<!-- Add Stock Modal -->
<div id="addStockForm" style="display: none;" class="card">
    <h3>Add Stock to Product</h3>
    <form method="POST" action="">
        <input type="hidden" id="stock_product_id" name="product_id">
        <p>Adding stock to: <strong id="stock_product_name"></strong></p>

        <div class="form-group">
            <label for="quantity">Quantity to Add:</label>
            <input type="number" id="quantity" name="quantity" min="1" required>
        </div>

        <div class="form-group">
            <label for="source">Stock Source:</label>
            <select id="source" name="source" required>
                <option value="">Select Source</option>
                <option value="purchase">Purchase/Supplier Delivery</option>
                <option value="production">Production/Manufacturing</option>
            </select>
        </div>

        <div style="background-color: #fff3cd; padding: 10px; border-radius: 4px; margin-bottom: 15px;">
            <strong>Note:</strong> In production use, stock should be added through the Production section.
            This manual addition is for testing or special cases only.
        </div>

        <button type="submit" name="add_stock" class="btn btn-primary">Add Stock</button>
        <button type="button" onclick="cancelAddStock()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<!-- Edit Product Modal (simplified as inline form) -->
<div id="editForm" style="display: none;" class="card">
    <h3>Edit Product</h3>
    <form method="POST" action="" enctype="multipart/form-data">
        <input type="hidden" id="edit_id" name="id">
        <div class="form-group">
            <label for="edit_name">Product Name:</label>
            <input type="text" id="edit_name" name="name" required>
        </div>

        <div class="form-group">
            <label for="edit_description">Description:</label>
            <textarea id="edit_description" name="description"></textarea>
        </div>

        <div class="form-group">
            <label for="edit_price">Price:</label>
            <input type="number" id="edit_price" name="price" step="0.01" min="0" required>
        </div>

        <div class="form-group">
            <label for="edit_category">Category:</label>
            <select id="edit_category" name="category">
                <option value="">Select Category</option>
                <?php foreach ($categoriesList as $cat): ?>
                    <option value="<?php echo htmlspecialchars($cat); ?>"><?php echo htmlspecialchars($cat); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="edit_quality">Quality:</label>
            <input type="text" id="edit_quality" name="quality" required>
        </div>

        <div class="form-group">
            <label for="edit_minimum_selling_price">Minimum Selling Price (XAF):</label>
            <input type="number" id="edit_minimum_selling_price" name="minimum_selling_price" step="0.01" min="0">
        </div>

        <div class="form-group">
            <label for="edit_supplier_id">Supplier:</label>
            <select id="edit_supplier_id" name="supplier_id">
                <option value="">Select Supplier</option>
                <?php foreach ($suppliers as $supplier): ?>
                    <option value="<?php echo (int) $supplier['id']; ?>"><?php echo htmlspecialchars($supplier['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="edit_picture">Replace Picture (optional, JPG/PNG/GIF/WEBP, max 5 MB):</label>
            <input type="file" id="edit_picture" name="picture" accept="image/jpeg,image/png,image/gif,image/webp">
            <div id="edit_picture_preview" style="margin-top: 8px;"></div>
        </div>

        <div class="form-group">
            <label for="edit_status">Status:</label>
            <select id="edit_status" name="status" required>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
            </select>
        </div>

        <button type="submit" name="edit_product" class="btn btn-primary">Update Product</button>
        <button type="button" onclick="cancelEdit()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<script>
function addProductRow() {
    const container = document.getElementById('productsContainer');
    const firstRow = container.querySelector('.product-row');
    const newRow = firstRow.cloneNode(true);

    // Clear values in the new row
    const inputs = newRow.querySelectorAll('input');
    const selects = newRow.querySelectorAll('select');
    inputs.forEach(input => input.value = '');
    selects.forEach(select => {
        select.selectedIndex = 0;
        if (select.name === 'statuses[]') {
            select.value = 'active';
        }
    });
    newRow.querySelector('input[name="qualities[]"]').value = 'good';

    container.appendChild(newRow);

    // Refresh searchable dropdowns for the new select elements
    if (typeof refreshSearchableDropdowns === 'function') {
        refreshSearchableDropdowns();
    }
}

function removeProductRow(button) {
    const container = document.getElementById('productsContainer');
    const rows = container.querySelectorAll('.product-row');

    if (rows.length > 1) {
        button.closest('.product-row').remove();
    } else {
        alert('You must have at least one product.');
    }
}

function clearProductsForm() {
    if (confirm('Are you sure you want to clear the form?')) {
        document.getElementById('productsForm').reset();
        // Reset to single row
        const container = document.getElementById('productsContainer');
        const rows = container.querySelectorAll('.product-row');
        for (let i = 1; i < rows.length; i++) {
            rows[i].remove();
        }
        // Clear the first row values
        const firstRow = rows[0];
        const inputs = firstRow.querySelectorAll('input');
        inputs.forEach(input => {
            if (input.name === 'qualities[]') {
                input.value = 'good';
            } else {
                input.value = '';
            }
        });
    }
}

function editProduct(button) {
    const product = JSON.parse(button.dataset.product);
    document.getElementById('edit_id').value = product.id;
    document.getElementById('edit_name').value = product.name;
    document.getElementById('edit_description').value = product.description || '';
    document.getElementById('edit_price').value = product.price;
    document.getElementById('edit_category').value = product.category || '';
    document.getElementById('edit_quality').value = product.quality || 'good';
    document.getElementById('edit_minimum_selling_price').value = product.minimumPrice;
    document.getElementById('edit_supplier_id').value = product.supplierId || '';
    document.getElementById('edit_status').value = product.status || 'active';
    const picturePreview = document.getElementById('edit_picture_preview');
    picturePreview.textContent = '';
    if (product.picture) {
        const image = document.createElement('img');
        image.src = '../' + product.picture;
        image.alt = 'Current product picture';
        image.style.cssText = 'width: 64px; height: 64px; object-fit: cover;';
        picturePreview.appendChild(image);
    }
    document.getElementById('editForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('editForm').offsetTop);
}

function cancelEdit() {
    document.getElementById('editForm').style.display = 'none';
}

function addStock(id, name) {
    document.getElementById('stock_product_id').value = id;
    document.getElementById('stock_product_name').textContent = name;
    document.getElementById('addStockForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('addStockForm').offsetTop);
}

function cancelAddStock() {
    document.getElementById('addStockForm').style.display = 'none';
}
</script>

<?php include '../includes/footer.php'; ?>