// Dashboard functionality for smooth scrolling and section management

document.addEventListener('DOMContentLoaded', function() {
    // Smooth scrolling for anchor links
    const anchorLinks = document.querySelectorAll('a[href^="#"]');
    
    anchorLinks.forEach(link => {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            
            const targetId = this.getAttribute('href').substring(1);
            const targetElement = document.getElementById(targetId);
            
            if (targetElement) {
                // Add visual feedback
                this.style.opacity = '0.7';
                setTimeout(() => {
                    this.style.opacity = '1';
                }, 200);
                
                // Smooth scroll to target
                targetElement.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
                
                // Highlight the target section temporarily
                targetElement.style.transition = 'all 0.3s ease';
                targetElement.style.transform = 'scale(1.02)';
                targetElement.style.boxShadow = '0 4px 15px rgba(0,123,255,0.3)';
                
                setTimeout(() => {
                    targetElement.style.transform = 'scale(1)';
                    targetElement.style.boxShadow = '0 2px 5px rgba(0,0,0,0.1)';
                }, 500);
            }
        });
    });
    
    // Add loading states for form submissions
    const forms = document.querySelectorAll('form');
    forms.forEach(form => {
        form.addEventListener('submit', function() {
            const submitBtn = this.querySelector('button[type="submit"]');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = 'Processing...';
                submitBtn.style.opacity = '0.7';
            }
        });
    });
    
    // Add hover effects to cards
    const cards = document.querySelectorAll('.card');
    cards.forEach(card => {
        card.addEventListener('mouseenter', function() {
            this.style.transition = 'transform 0.2s ease, box-shadow 0.2s ease';
            this.style.transform = 'translateY(-2px)';
            this.style.boxShadow = '0 4px 10px rgba(0,0,0,0.15)';
        });
        
        card.addEventListener('mouseleave', function() {
            this.style.transform = 'translateY(0)';
            this.style.boxShadow = '0 2px 5px rgba(0,0,0,0.1)';
        });
    });
    
    // Auto-refresh production statistics every 5 minutes
    setInterval(function() {
        // Only refresh if user is still on the page
        if (!document.hidden) {
            location.reload();
        }
    }, 300000); // 5 minutes
    
    // Add confirmation for production recording
    const productionForm = document.querySelector('form[method="POST"]');
    if (productionForm) {
        productionForm.addEventListener('submit', function(e) {
            const productSelect = this.querySelector('#product_id');
            const quantityInput = this.querySelector('#quantity');
            
            if (productSelect && quantityInput) {
                const productName = productSelect.options[productSelect.selectedIndex].text;
                const quantity = quantityInput.value;
                
                if (!confirm(`Are you sure you want to record production of ${quantity} units of ${productName}?`)) {
                    e.preventDefault();
                    const submitBtn = this.querySelector('button[type="submit"]');
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = 'Record Production';
                        submitBtn.style.opacity = '1';
                    }
                }
            }
        });
    }
});

// Function to highlight low stock items
function highlightLowStock() {
    const stockCells = document.querySelectorAll('td');
    stockCells.forEach(cell => {
        const stockValue = parseInt(cell.textContent);
        if (!isNaN(stockValue) && stockValue < 10) {
            cell.style.color = '#dc3545';
            cell.style.fontWeight = 'bold';
        } else if (!isNaN(stockValue) && stockValue < 20) {
            cell.style.color = '#ffc107';
            cell.style.fontWeight = 'bold';
        }
    });
}

// Call highlight function when page loads
document.addEventListener('DOMContentLoaded', highlightLowStock);