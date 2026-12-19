(() => {
    const sky = document.querySelector('.login-sky');
    const weather = sky.querySelector('.weather');
    // Northern hemisphere seasons, starting in December.
    const season = ['winter', 'spring', 'summer', 'autumn'][Math.floor(((new Date().getMonth() + 1) % 12) / 3)];
    sky.dataset.season = season;

    const particles = document.createDocumentFragment();
    for (let i = 0; i < 38; i++) {
        const mote = document.createElement('i');
        const depth = Math.random();
        const duration = 22 - depth * 12;
        mote.style.left = (i + Math.random()) * 100 / 38 + '%';
        mote.style.fontSize = 1.5 + depth * 3 + 'px';
        mote.style.opacity = 0.3 + depth * 0.6;
        mote.style.animationDuration = duration + 's';
        mote.style.animationDelay = -Math.random() * duration + 's';
        particles.append(mote);
    }
    weather.append(particles);
})();
