import './bootstrap';

document.addEventListener("DOMContentLoaded", function () {
    const emojis = ["🍃", "🌿", "🍂"];
    const container = document.getElementById("leaf-container");

    if (!container) {
        return; 
    }

    const total = 25;

    for (let i = 0; i < total; i++) {
        const leaf = document.createElement("div");
        leaf.classList.add("leaf");

        leaf.innerText = emojis[Math.floor(Math.random() * emojis.length)];

        const x = Math.random() * 100;
        const y = Math.random() * 100;

        leaf.style.left = x + "vw";
        leaf.style.top = y + "vh";

        const size = 2 + Math.random() * 3;
        const rotate = Math.random() * 360;

        /* FIX: single transform only */
        leaf.style.transform = `rotate(${rotate}deg)`;

        leaf.style.fontSize = size + "rem";
        leaf.style.opacity = 0.05 + Math.random() * 0.1;

        leaf.style.animationDuration = (4 + Math.random() * 4) + "s";

        container.appendChild(leaf);
    }
});