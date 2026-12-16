<!DOCTYPE html>
<html lang="en" class="restaurant-document">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Visit Tansioco Round Table Eatery in Balayan, Batangas.">
    <title>Tansioco Round Table Eatery</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="styles.css">
</head>
<body class="restaurant-home">
    <nav class="navbar navbar-expand-lg bg-white border-bottom sticky-top" aria-label="Main navigation">
        <div class="container">
            <a class="navbar-brand" href="#home">Tansioco <span class="restaurant-brand-subtitle">Round Table Eatery</span></a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#restaurantNav" aria-controls="restaurantNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="restaurantNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
                    <li class="nav-item"><a class="nav-link" href="#home">Home</a></li>
                    <li class="nav-item"><a class="nav-link" href="#about">About</a></li>
                    <li class="nav-item"><a class="nav-link" href="#gallery">Gallery</a></li>
                    <li class="nav-item"><a class="nav-link" href="#contact">Contact</a></li>
                    <li class="nav-item ms-lg-2"><a class="btn btn-primary" href="login.php">Login</a></li>
                </ul>
            </div>
        </div>
    </nav>

    <main>
        <section class="restaurant-hero" id="home" aria-labelledby="home-heading">
            <div class="container restaurant-hero-grid">
                <div class="restaurant-hero-copy">
                    <p class="restaurant-eyebrow" data-hero-step><span aria-hidden="true">✦</span> Tansioco Round Table Eatery <span aria-hidden="true">✦</span></p>
                    <h1 id="home-heading" data-hero-step>Come hungry.<br><em>Leave happy.</em></h1>
                    <p class="restaurant-hero-lead" data-hero-step>Welcome to our table in Balayan, Batangas. We’re glad you’re here.</p>
                    <div class="restaurant-hero-actions" data-hero-step>
                        <a class="btn btn-primary btn-lg" href="#contact">Find us</a>
                        <a class="restaurant-text-link" href="#gallery">Take a look <span aria-hidden="true">→</span></a>
                    </div>
                    <p class="restaurant-hero-location" data-hero-step><span aria-hidden="true">●</span> Jamaica Subd., Balayan, Batangas</p>
                </div>
                <figure class="restaurant-hero-photo mb-0" data-parallax>
                    <a class="restaurant-photo-trigger restaurant-hero-trigger" href="assets/restaurant-noodles-crispy-pata.webp" data-photo-view aria-label="Open a larger photo of noodles and crispy pata" aria-haspopup="dialog">
                        <img class="restaurant-hero-image" src="assets/restaurant-noodles-crispy-pata.webp" alt="Noodles and crispy pata ready to share" width="680" height="508" fetchpriority="high">
                    </a>
                    <figcaption><span>Gather</span><span>around the table</span></figcaption>
                    <span class="restaurant-photo-stamp" aria-hidden="true">Made for<br>sharing</span>
                </figure>
            </div>
        </section>

        <section class="restaurant-about" id="about" aria-labelledby="about-heading">
            <div class="container restaurant-about-grid">
                <div class="restaurant-about-copy" data-reveal="left">
                    <p class="restaurant-eyebrow">A place to gather</p>
                    <h2 id="about-heading">Your table<br>is waiting.</h2>
                    <p>Come by for a meal in Balayan. Find us at Jamaica Subd., Brgy. Caloocan, or give us a call if you need directions.</p>
                    <a class="restaurant-text-link" href="#contact">Plan your visit <span aria-hidden="true">→</span></a>
                    <span class="restaurant-about-mark" aria-hidden="true">T</span>
                </div>
                <figure class="restaurant-sign-photo mb-0" data-reveal="right">
                    <a class="restaurant-photo-trigger restaurant-sign-trigger" href="assets/restaurant-sign.jpg" data-photo-view aria-label="Open a larger photo of the restaurant sign" aria-haspopup="dialog">
                        <img src="assets/restaurant-sign.jpg" alt="Tansioco Round Table Restaurant sign outside the Balayan eatery" width="980" height="200" loading="lazy">
                    </a>
                    <figcaption><span>Our place in Balayan</span><span>Jamaica Subd., Brgy. Caloocan</span></figcaption>
                </figure>
            </div>
        </section>

        <section class="restaurant-gallery" id="gallery" aria-labelledby="gallery-heading">
            <div class="container">
                <div class="restaurant-gallery-heading" data-reveal="up">
                    <div><p class="restaurant-eyebrow">A little taste of Tansioco</p><h2 id="gallery-heading">Good food.<br><em>Good company.</em></h2></div>
                    <p>Pull up a chair and make yourself at home.</p>
                </div>
                <div class="restaurant-gallery-grid">
                    <figure class="restaurant-gallery-item restaurant-gallery-main mb-0" data-reveal="left">
                        <a class="restaurant-photo-trigger restaurant-gallery-trigger" href="assets/crispy-pata.webp" data-photo-view aria-label="Open a larger photo of crispy pata" aria-haspopup="dialog">
                            <img class="restaurant-gallery-image" src="assets/crispy-pata.webp" alt="Crispy pata ready to share at the table" width="680" height="508" loading="lazy">
                        </a>
                        <figcaption><span>Gather around</span><span>Good things are shared</span></figcaption>
                    </figure>
                    <figure class="restaurant-gallery-item restaurant-gallery-secondary mb-0" data-reveal="right">
                        <a class="restaurant-photo-trigger restaurant-gallery-trigger" href="assets/crispy-pata-plates.webp" data-photo-view aria-label="Open a larger photo of the plates on the table" aria-haspopup="dialog">
                            <img class="restaurant-gallery-image" src="assets/crispy-pata-plates.webp" alt="Plates of crispy pata on the table" width="680" height="507" loading="lazy">
                        </a>
                        <figcaption><span>Made for the table</span></figcaption>
                    </figure>
                    <p class="restaurant-gallery-note"><span aria-hidden="true">✳</span> A seat is always better when shared.</p>
                </div>
            </div>
        </section>

        <section class="restaurant-contact" id="contact" aria-labelledby="contact-heading">
            <div class="container restaurant-contact-inner">
                <div class="restaurant-contact-intro" data-reveal="left">
                    <p class="restaurant-eyebrow">Come say hello</p>
                    <h2 id="contact-heading">We’d love<br>to see you.</h2>
                </div>
                <div class="restaurant-contact-details" data-reveal="right">
                    <div class="restaurant-contact-block">
                        <span class="restaurant-contact-label">Find us</span>
                        <address>Jamaica Subd., Brgy. Caloocan,<br>Balayan, Batangas</address>
                    </div>
                    <div class="restaurant-contact-block">
                        <span class="restaurant-contact-label">Give us a call</span>
                        <a href="tel:+639163142738">0916 314 2738</a>
                        <a href="tel:+639169571233">0916 957 1233</a>
                    </div>
                </div>
                <span class="restaurant-contact-sun" aria-hidden="true">✳</span>
            </div>
        </section>
    </main>

    <footer class="restaurant-footer">
        <div class="container restaurant-footer-grid">
            <div class="restaurant-footer-brand">
                <a href="#home">Tansioco Round Table Eatery</a>
                <p>Jamaica Subd., Brgy. Caloocan,<br>Balayan, Batangas</p>
            </div>
            <nav class="restaurant-footer-nav" aria-label="Footer navigation">
                <a href="#home">Home</a>
                <a href="#about">About</a>
                <a href="#gallery">Gallery</a>
                <a href="#contact">Contact</a>
                <a href="employer login.php">Employer Login</a>
            </nav>
            <div class="restaurant-footer-contact">
                <a href="tel:+639163142738">0916 314 2738</a>
                <a href="tel:+639169571233">0916 957 1233</a>
            </div>
            <p class="restaurant-copyright">&copy; <?= date('Y') ?> Tansioco Round Table Eatery</p>
        </div>
    </footer>
    <dialog class="restaurant-lightbox" aria-label="Restaurant photo viewer" data-photo-dialog>
        <div class="restaurant-lightbox-frame">
            <button class="restaurant-lightbox-close" type="button" data-photo-close aria-label="Close photo viewer">Close <span aria-hidden="true">×</span></button>
            <button class="restaurant-lightbox-nav restaurant-lightbox-previous" type="button" data-photo-previous aria-label="Previous photo">‹</button>
            <figure class="restaurant-lightbox-content mb-0">
                <img class="restaurant-lightbox-image" src="" alt="" data-photo-large>
                <figcaption data-photo-caption></figcaption>
            </figure>
            <button class="restaurant-lightbox-nav restaurant-lightbox-next" type="button" data-photo-next aria-label="Next photo">›</button>
        </div>
    </dialog>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="restaurant-home.js"></script>
</body>
</html>
