// Universal Searchable Dropdown Functionality

document.addEventListener('DOMContentLoaded', function() {
    // Initialize all searchable dropdowns
    initializeSearchableDropdowns();
});

function initializeSearchableDropdowns() {
    // Find all select elements and make them searchable
    const selects = document.querySelectorAll('select');
    
    selects.forEach(select => {
        // Skip if already converted or marked as no-searchable
        if (select.classList.contains('searchable-converted') ||
            select.classList.contains('no-searchable')) {
            return;
        }

        makeDropdownSearchable(select);
    });
}

function makeDropdownSearchable(originalSelect) {
    // Mark as converted to avoid double processing
    originalSelect.classList.add('searchable-converted');
    
    // Create wrapper container
    const wrapper = document.createElement('div');
    wrapper.className = 'searchable-dropdown-wrapper';
    wrapper.style.cssText = 'position: relative; width: 100%;';
    
    // Create search input
    const searchInput = document.createElement('input');
    searchInput.type = 'text';
    searchInput.className = 'searchable-dropdown-input';
    searchInput.placeholder = 'Search options...';
    searchInput.style.cssText = `
        width: 100%; 
        padding: 8px 30px 8px 8px; 
        border: 1px solid #ddd; 
        border-radius: 4px; 
        font-size: 16px;
        background: white;
    `;
    
    // Create dropdown arrow
    const arrow = document.createElement('div');
    arrow.className = 'searchable-dropdown-arrow';
    arrow.innerHTML = '▼';
    arrow.style.cssText = `
        position: absolute; 
        right: 10px; 
        top: 50%; 
        transform: translateY(-50%); 
        pointer-events: none; 
        color: #666;
        font-size: 12px;
    `;
    
    // Create options container
    const optionsContainer = document.createElement('div');
    optionsContainer.className = 'searchable-dropdown-options';
    optionsContainer.style.cssText = `
        position: absolute; 
        top: 100%; 
        left: 0; 
        right: 0; 
        background: white; 
        border: 1px solid #ddd; 
        border-top: none; 
        border-radius: 0 0 4px 4px; 
        max-height: 200px; 
        overflow-y: auto; 
        z-index: 1000; 
        display: none;
    `;
    
    // Store original options
    const originalOptions = Array.from(originalSelect.options);
    let selectedValue = originalSelect.value;
    let selectedText = originalSelect.options[originalSelect.selectedIndex]?.text || '';
    
    // Set initial input value
    if (selectedText && selectedText !== 'Select Product' && selectedText !== 'Select Product to Produce' && selectedText !== '') {
        searchInput.value = selectedText;
    }
    
    // Create option elements
    function createOptions(filteredOptions = originalOptions) {
        optionsContainer.innerHTML = '';
        
        if (filteredOptions.length === 0) {
            const noResults = document.createElement('div');
            noResults.className = 'searchable-dropdown-option no-results';
            noResults.textContent = 'No options found';
            noResults.style.cssText = 'padding: 8px 12px; color: #666; font-style: italic;';
            optionsContainer.appendChild(noResults);
            return;
        }
        
        filteredOptions.forEach(option => {
            if (option.value === '') return; // Skip empty options
            
            const optionDiv = document.createElement('div');
            optionDiv.className = 'searchable-dropdown-option';
            optionDiv.textContent = option.text;
            optionDiv.dataset.value = option.value;
            optionDiv.style.cssText = `
                padding: 8px 12px; 
                cursor: pointer; 
                border-bottom: 1px solid #f0f0f0;
                transition: background-color 0.2s;
            `;
            
            // Highlight selected option
            if (option.value === selectedValue) {
                optionDiv.style.backgroundColor = '#e3f2fd';
                optionDiv.style.fontWeight = 'bold';
            }
            
            // Add hover effect
            optionDiv.addEventListener('mouseenter', function() {
                if (this.dataset.value !== selectedValue) {
                    this.style.backgroundColor = '#f5f5f5';
                }
            });
            
            optionDiv.addEventListener('mouseleave', function() {
                if (this.dataset.value !== selectedValue) {
                    this.style.backgroundColor = '';
                }
            });
            
            // Handle option selection
            optionDiv.addEventListener('click', function() {
                selectedValue = this.dataset.value;
                selectedText = this.textContent;
                searchInput.value = selectedText;
                originalSelect.value = selectedValue;

                // Set the selectedIndex to match the selected value
                const allOptions = Array.from(originalSelect.options);
                const selectedIndex = allOptions.findIndex(option => option.value === selectedValue);
                if (selectedIndex !== -1) {
                    originalSelect.selectedIndex = selectedIndex;
                }

                // Trigger change event on original select
                const changeEvent = new Event('change', { bubbles: true });
                originalSelect.dispatchEvent(changeEvent);

                optionsContainer.style.display = 'none';
                arrow.innerHTML = '▼';

                // Update option highlighting
                createOptions();
            });
            
            optionsContainer.appendChild(optionDiv);
        });
    }
    
    // Initialize options
    createOptions();
    
    // Handle search input
    searchInput.addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase();
        const filteredOptions = originalOptions.filter(option => 
            option.text.toLowerCase().includes(searchTerm) && option.value !== ''
        );
        createOptions(filteredOptions);
        
        if (!optionsContainer.style.display || optionsContainer.style.display === 'none') {
            optionsContainer.style.display = 'block';
            arrow.innerHTML = '▲';
        }
    });
    
    // Handle input focus
    searchInput.addEventListener('focus', function() {
        optionsContainer.style.display = 'block';
        arrow.innerHTML = '▲';
        createOptions(); // Refresh options
    });
    
    // Handle input blur (with delay to allow option clicks)
    searchInput.addEventListener('blur', function() {
        setTimeout(() => {
            optionsContainer.style.display = 'none';
            arrow.innerHTML = '▼';
        }, 200);
    });
    
    // Handle keyboard navigation
    searchInput.addEventListener('keydown', function(e) {
        const options = optionsContainer.querySelectorAll('.searchable-dropdown-option:not(.no-results)');
        let currentIndex = -1;
        
        // Find currently highlighted option
        for (let i = 0; i < options.length; i++) {
            if (options[i].style.backgroundColor === 'rgb(227, 242, 253)' || options[i].style.fontWeight === 'bold') {
                currentIndex = i;
                break;
            }
        }
        
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            currentIndex = Math.min(currentIndex + 1, options.length - 1);
            highlightOption(options, currentIndex);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            currentIndex = Math.max(currentIndex - 1, 0);
            highlightOption(options, currentIndex);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (currentIndex >= 0 && options[currentIndex]) {
                options[currentIndex].click();
            }
        } else if (e.key === 'Escape') {
            optionsContainer.style.display = 'none';
            arrow.innerHTML = '▼';
            searchInput.blur();
        }
    });
    
    function highlightOption(options, index) {
        // Remove previous highlighting
        options.forEach(opt => {
            opt.style.backgroundColor = '';
            opt.style.fontWeight = '';
        });
        
        // Highlight current option
        if (options[index]) {
            options[index].style.backgroundColor = '#e3f2fd';
            options[index].style.fontWeight = 'bold';
            options[index].scrollIntoView({ block: 'nearest' });
        }
    }
    
    // Insert wrapper before original select
    originalSelect.parentNode.insertBefore(wrapper, originalSelect);
    
    // Add elements to wrapper
    wrapper.appendChild(searchInput);
    wrapper.appendChild(arrow);
    wrapper.appendChild(optionsContainer);
    
    // Hide original select (but keep it submittable)
    originalSelect.style.visibility = 'hidden';
    
    // Handle clicks outside to close dropdown
    document.addEventListener('click', function(e) {
        if (!wrapper.contains(e.target)) {
            optionsContainer.style.display = 'none';
            arrow.innerHTML = '▼';
        }
    });
}

// Function to refresh searchable dropdowns (useful for dynamically added selects)
function refreshSearchableDropdowns() {
    // Re-run initialization to catch any new elements
    initializeSearchableDropdowns();
}

const style = document.createElement('style');
style.textContent = `
.searchable-dropdown-wrapper {
    position: relative;
    display: inline-block;
    width: 100%;
    min-height: 38px;
}

.searchable-dropdown-option:hover {
    background-color: #f5f5f5 !important;
}

.searchable-dropdown-option.selected {
    background-color: #e3f2fd !important;
    font-weight: bold !important;
}

.searchable-dropdown-options {
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
}

.searchable-dropdown-options::-webkit-scrollbar {
    width: 6px;
}

.searchable-dropdown-options::-webkit-scrollbar-track {
    background: #f1f1f1;
}

.searchable-dropdown-options::-webkit-scrollbar-thumb {
    background: #c1c1c1;
    border-radius: 3px;
}

.searchable-dropdown-options::-webkit-scrollbar-thumb:hover {
    background: #a8a8a8;
}
`;
document.head.appendChild(style);