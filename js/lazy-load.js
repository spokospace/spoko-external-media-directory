// lazy-load.js
document.addEventListener('DOMContentLoaded', () => {
    // Configuration for Intersection Observer
    const observerConfig = {
        root: null, // use viewport
        rootMargin: '50px', // start loading when image is 50px from viewport
        threshold: 0.1
    };

    // Create observer for thumbnails
    const imageObserver = new IntersectionObserver((entries, observer) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                const img = entry.target;
                if (img.dataset.src) {
                    img.src = img.dataset.src;
                    img.removeAttribute('data-src');
                }
                observer.unobserve(img); // Stop observing once loaded
            }
        });
    }, observerConfig);

    // Helper function to initialize lazy loading
    const initLazyLoading = () => {
        const mediaGrid = document.querySelector('.media-grid');
        if (!mediaGrid) return;

        // Find all thumbnails
        const thumbnails = mediaGrid.querySelectorAll('.thumbnail img');
        
        thumbnails.forEach(img => {
            if (img.src) {
                // Store original src in data attribute
                img.dataset.src = img.src;
                // Set a lightweight placeholder or blur
                img.src = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"%3E%3C/svg%3E';
                // Add loading class for styling
                img.classList.add('lazy-loading');
                // Start observing this image
                imageObserver.observe(img);
            }
        });
    };

    // Initialize on page load
    initLazyLoading();

    // Handle dynamic content loading (for infinite scroll or AJAX updates)
    const mediaObserver = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            if (mutation.addedNodes.length) {
                initLazyLoading();
            }
        });
    });

    // Start observing media grid for changes
    const mediaGrid = document.querySelector('.media-grid');
    if (mediaGrid) {
        mediaObserver.observe(mediaGrid, {
            childList: true,
            subtree: true
        });
    }
});