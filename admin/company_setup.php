<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';

$pageTitle = 'Company Setup';

$message = '';
$error = '';

// Create company_settings table if not exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS company_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_name VARCHAR(255) DEFAULT '',
        logo VARCHAR(255) DEFAULT '',
        slogan VARCHAR(255) DEFAULT '',
        contact_info VARCHAR(255) DEFAULT '',
        address TEXT,
        registration_name VARCHAR(255) DEFAULT '',
        registration_documents VARCHAR(255) DEFAULT '',
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    
    // Insert default row if none exists
    $check = $pdo->query("SELECT COUNT(*) FROM company_settings")->fetchColumn();
    if ($check == 0) {
        $stmt = $pdo->prepare("INSERT INTO company_settings (company_name, slogan, contact_info, address) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            'Gods Firm Ltd',
            'Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials',
            '+237 674 290 419 / 652 462 625 / 673 689 292',
            'Meta Quarters (behind crystal hotel)'
        ]);
    }
} catch (Exception $e) {
    $error = 'Database error: ' . $e->getMessage();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $company_name = trim($_POST['company_name'] ?? '');
    $slogan = trim($_POST['slogan'] ?? '');
    $contact_info = trim($_POST['contact_info'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $registration_name = trim($_POST['registration_name'] ?? '');
    
    $logo = '';
    $registration_documents = '';
    
    // Handle logo upload
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = '../uploads/company/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $ext = pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION);
        $filename = 'logo_' . time() . '.' . $ext;
        $target = $uploadDir . $filename;
        if (move_uploaded_file($_FILES['logo']['tmp_name'], $target)) {
            $logo = 'uploads/company/' . $filename;
        }
    }
    
    // Handle registration documents upload
    if (isset($_FILES['registration_documents']) && $_FILES['registration_documents']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = '../uploads/company/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $ext = pathinfo($_FILES['registration_documents']['name'], PATHINFO_EXTENSION);
        $filename = 'regdoc_' . time() . '.' . $ext;
        $target = $uploadDir . $filename;
        if (move_uploaded_file($_FILES['registration_documents']['tmp_name'], $target)) {
            $registration_documents = 'uploads/company/' . $filename;
        }
    }
    
    try {
        $stmt = $pdo->prepare("SELECT id, logo, registration_documents FROM company_settings ORDER BY id DESC LIMIT 1");
        $stmt->execute();
        $current = $stmt->fetch();
        
        if ($current) {
            $updateLogo = $logo !== '' ? $logo : ($current['logo'] ?? '');
            $updateRegDoc = $registration_documents !== '' ? $registration_documents : ($current['registration_documents'] ?? '');
            $stmt = $pdo->prepare("UPDATE company_settings SET company_name=?, logo=?, slogan=?, contact_info=?, address=?, registration_name=?, registration_documents=? WHERE id=?");
            $stmt->execute([$company_name, $updateLogo, $slogan, $contact_info, $address, $registration_name, $updateRegDoc, $current['id']]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO company_settings (company_name, logo, slogan, contact_info, address, registration_name, registration_documents) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([$company_name, $logo, $slogan, $contact_info, $address, $registration_name, $registration_documents]);
        }
        $message = 'Company settings updated successfully!';
    } catch (Exception $e) {
        $error = 'Failed to update: ' . $e->getMessage();
    }
}

// Get current settings
$settings = $pdo->query("SELECT * FROM company_settings ORDER BY id DESC LIMIT 1")->fetch() ?: [];
?>
<?php include '../includes/header.php'; ?>

<h2>Company Setup</h2>
<p>Update your company information</p>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card">
    <form method="POST" action="" enctype="multipart/form-data">
        <div class="form-group">
            <label for="company_name">Company Name</label>
            <input type="text" id="company_name" name="company_name" value="<?php echo htmlspecialchars($settings['company_name'] ?: 'Gods Firm Ltd'); ?>" placeholder="Enter company name">
        </div>
        
        <div class="form-group">
            <label for="slogan">Slogan</label>
            <input type="text" id="slogan" name="slogan" value="<?php echo htmlspecialchars($settings['slogan'] ?: 'Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials'); ?>" placeholder="Enter company slogan">
        </div>
        
        <div class="form-group">
            <label for="contact_info">Contact Information</label>
            <input type="text" id="contact_info" name="contact_info" value="<?php echo htmlspecialchars($settings['contact_info'] ?: '+237 674 290 419 / 652 462 625 / 673 689 292'); ?>" placeholder="Phone/Email">
        </div>
        
        <div class="form-group">
            <label for="address">Address</label>
            <textarea id="address" name="address" rows="3" placeholder="Enter company address"><?php echo htmlspecialchars($settings['address'] ?: 'Meta Quarters (behind crystal hotel)'); ?></textarea>
        </div>
        
        <div class="form-group">
            <label for="registration_name">Registration Name</label>
            <input type="text" id="registration_name" name="registration_name" value="<?php echo htmlspecialchars($settings['registration_name'] ?? ''); ?>" placeholder="Registered company name">
        </div>
        
        <div class="form-group">
            <label for="logo">Company Logo</label>
            <?php if (!empty($settings['logo'])): ?>
                <div style="margin-bottom: 10px;">
                    <img src="../<?php echo htmlspecialchars($settings['logo']); ?>" alt="Logo" style="max-height: 80px; max-width: 200px;">
                </div>
            <?php endif; ?>
            <input type="file" id="logo" name="logo" accept="image/*">
            <small style="color: #666;">Leave empty to keep current logo</small>
        </div>
        
        <div class="form-group">
            <label for="registration_documents">Registration Documents</label>
            <?php if (!empty($settings['registration_documents'])): ?>
                <div style="margin-bottom: 10px;">
                    <a href="../<?php echo htmlspecialchars($settings['registration_documents']); ?>" target="_blank" class="btn btn-secondary" style="font-size: 12px;">View Current Document</a>
                </div>
            <?php endif; ?>
            <input type="file" id="registration_documents" name="registration_documents" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
            <small style="color: #666;">Leave empty to keep current document</small>
        </div>
        
        <button type="submit" class="btn btn-primary">Save Settings</button>
    </form>
</div>

<?php include '../includes/footer.php'; ?>