(() => {
    const page = document.body;
    const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
    const supportsMotion = !reduceMotion.matches;

    if (supportsMotion) {
        page.classList.add("restaurant-motion-ready");

        const revealTargets = [...document.querySelectorAll("[data-reveal]")];
        if ("IntersectionObserver" in window) {
            const revealObserver = new IntersectionObserver((entries, observer) => {
                entries.forEach((entry) => {
                    if (!entry.isIntersecting) return;
                    entry.target.classList.add("restaurant-reveal", "is-visible");
                    observer.unobserve(entry.target);
                });
            }, { threshold: 0.12, rootMargin: "0px 0px -36px 0px" });

            revealTargets.forEach((target) => {
                target.classList.add("restaurant-reveal");
                revealObserver.observe(target);
            });
        }
    }

    const navLinks = [...document.querySelectorAll('.restaurant-home .navbar a[href^="#"]')];
    const navSections = navLinks
        .map((link) => document.querySelector(link.getAttribute("href")))
        .filter(Boolean);
    const navCollapse = document.querySelector("#restaurantNav");

    navLinks.forEach((link) => {
        link.addEventListener("click", () => {
            if (navCollapse?.classList.contains("show") && window.bootstrap?.Collapse) {
                window.bootstrap.Collapse.getOrCreateInstance(navCollapse).hide();
            }
        });
    });

    if ("IntersectionObserver" in window && navSections.length) {
        const sectionObserver = new IntersectionObserver((entries) => {
            const current = entries.filter((entry) => entry.isIntersecting)
                .sort((a, b) => b.intersectionRatio - a.intersectionRatio)[0];
            if (!current) return;

            navLinks.forEach((link) => {
                const active = link.hash === `#${current.target.id}`;
                link.classList.toggle("is-section-current", active);
                if (active) link.setAttribute("aria-current", "location");
                else link.removeAttribute("aria-current");
            });
        }, { threshold: [0, 0.15, 0.4], rootMargin: "-14% 0px -68% 0px" });

        navSections.forEach((section) => sectionObserver.observe(section));
    }

    const dialog = document.querySelector("[data-photo-dialog]");
    const largeImage = dialog?.querySelector("[data-photo-large]");
    const caption = dialog?.querySelector("[data-photo-caption]");
    const closeButton = dialog?.querySelector("[data-photo-close]");
    const photoTriggers = [...document.querySelectorAll("[data-photo-view]")];
    const photos = photoTriggers.map((trigger) => ({
        trigger,
        image: trigger.querySelector("img"),
    })).filter((photo) => photo.image);
    let currentPhoto = 0;
    let loadVersion = 0;

    const showPhoto = (index, animate = true) => {
        if (!largeImage || photos.length === 0) return;
        currentPhoto = (index + photos.length) % photos.length;
        const selected = photos[currentPhoto].image;
        const src = selected.currentSrc || selected.src;
        const version = ++loadVersion;

        if (animate && supportsMotion) largeImage.classList.add("is-changing");
        largeImage.alt = selected.alt;
        caption.textContent = selected.alt;

        const revealImage = () => {
            if (version === loadVersion) requestAnimationFrame(() => largeImage.classList.remove("is-changing"));
        };
        largeImage.onload = revealImage;
        largeImage.onerror = revealImage;
        largeImage.src = src;
        if (largeImage.complete && largeImage.naturalWidth) revealImage();
    };

    photoTriggers.forEach((trigger, index) => {
        trigger.addEventListener("click", (event) => {
            if (!dialog || typeof dialog.showModal !== "function") return;
            event.preventDefault();
            showPhoto(index, false);
            dialog.showModal();
            closeButton?.focus();
        });
    });

    dialog?.querySelector("[data-photo-previous]")?.addEventListener("click", () => showPhoto(currentPhoto - 1));
    dialog?.querySelector("[data-photo-next]")?.addEventListener("click", () => showPhoto(currentPhoto + 1));
    closeButton?.addEventListener("click", () => dialog.close());
    dialog?.addEventListener("click", (event) => {
        if (event.target === dialog) dialog.close();
    });
    dialog?.addEventListener("close", () => photos[currentPhoto]?.trigger.focus());
    dialog?.addEventListener("keydown", (event) => {
        if (event.key === "ArrowLeft") {
            event.preventDefault();
            showPhoto(currentPhoto - 1);
        } else if (event.key === "ArrowRight") {
            event.preventDefault();
            showPhoto(currentPhoto + 1);
        }
    });

    const heroPhoto = document.querySelector("[data-parallax]");
    const finePointer = window.matchMedia("(hover: hover) and (pointer: fine)");
    if (supportsMotion && finePointer.matches && heroPhoto) {
        let frame = 0;
        heroPhoto.addEventListener("pointermove", (event) => {
            if (event.pointerType !== "mouse") return;
            if (frame) cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                const bounds = heroPhoto.getBoundingClientRect();
                const offsetX = ((event.clientX - bounds.left) / bounds.width - 0.5) * 5;
                const offsetY = ((event.clientY - bounds.top) / bounds.height - 0.5) * 5;
                heroPhoto.style.setProperty("--photo-shift-x", `${offsetX.toFixed(1)}px`);
                heroPhoto.style.setProperty("--photo-shift-y", `${offsetY.toFixed(1)}px`);
                frame = 0;
            });
        }, { passive: true });

        heroPhoto.addEventListener("pointerleave", () => {
            if (frame) cancelAnimationFrame(frame);
            frame = 0;
            heroPhoto.style.setProperty("--photo-shift-x", "0px");
            heroPhoto.style.setProperty("--photo-shift-y", "0px");
        }, { passive: true });
    }
})();
