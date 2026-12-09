<?php if (hasRole('admin') || (isset($_SESSION["role"]) && in_array($_SESSION["role"], ["worker", "production_manager"], true))): ?>
        </main>
    </div>
<?php else: ?>
    </div>
<?php endif; ?>
    <footer class="site-footer">
        <div class="site-footer-content">
            <div class="site-footer-brand">
                <h2><?php echo htmlspecialchars($company['company_name'] ?? 'Gods Firm Ltd'); ?></h2>
                <?php if (!empty($company['slogan'])): ?>
                    <p><?php echo htmlspecialchars($company['slogan']); ?></p>
                <?php endif; ?>
            </div>
            <div class="site-footer-details">
                <?php if (!empty($company['address'])): ?>
                    <div class="site-footer-detail">
                        <strong>Address</strong>
                        <span><?php echo nl2br(htmlspecialchars($company['address'])); ?></span>
                    </div>
                <?php endif; ?>
                <?php if (!empty($company['contact_info'])): ?>
                    <div class="site-footer-detail">
                        <strong>Contact</strong>
                        <span><?php echo nl2br(htmlspecialchars($company['contact_info'])); ?></span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="site-footer-bottom">
            &copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($company['company_name'] ?? 'Gods Firm Ltd'); ?>. All rights reserved.
        </div>
    </footer>
    <script src="../js/searchable-dropdown.js"></script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const hamburger = document.querySelector(".hamburger");
            const navLinks = document.querySelector(".nav-links");
            const sidebarToggle = document.querySelector(".sidebar-toggle");
            const sidebar = document.querySelector("#app-sidebar");
            const layout = sidebar && sidebar.closest(".layout");

            if (sidebarToggle && sidebar && layout) {
                const setSidebarOpen = function(isOpen) {
                    layout.classList.toggle("sidebar-open", isOpen);
                    sidebarToggle.setAttribute("aria-expanded", String(isOpen));
                    sidebarToggle.setAttribute("aria-label", isOpen ? "Hide sidebar" : "Show sidebar");
                    sidebarToggle.textContent = isOpen ? "<" : ">";
                };

                sidebarToggle.addEventListener("click", function() {
                    setSidebarOpen(!layout.classList.contains("sidebar-open"));
                });

                document.addEventListener("keydown", function(event) {
                    if (event.key === "Escape") {
                        setSidebarOpen(false);
                    }
                });

                document.addEventListener("click", function(event) {
                    if (layout.classList.contains("sidebar-open") &&
                        !sidebar.contains(event.target) &&
                        !sidebarToggle.contains(event.target)) {
                        setSidebarOpen(false);
                    }
                });
            }

            if (hamburger && navLinks) {
                hamburger.addEventListener("click", function() {
                    hamburger.classList.toggle("active");
                    navLinks.classList.toggle("active");
                });

                document.addEventListener("click", function(event) {
                    if (!hamburger.contains(event.target) && !navLinks.contains(event.target)) {
                        hamburger.classList.remove("active");
                        navLinks.classList.remove("active");
                    }
                });
            }
        });
    </script>
</body>
</html>
