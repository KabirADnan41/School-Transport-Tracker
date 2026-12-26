<style>
    /* Shared school-bus look for the login page and the dashboard. */
    .bus-sky { background: linear-gradient(180deg, #bae6fd 0%, #e0f2fe 55%, #f0f9ff 100%); }
    .bus-body { background: linear-gradient(180deg, #fbbf24 0%, #f59e0b 100%); }
    .bus-glass { background: linear-gradient(160deg, #e0f2fe 0%, #bae6fd 60%, #7dd3fc 100%); }
    .bus-stripe {
        background-image: repeating-linear-gradient(90deg, #111827 0 28px, #1f2937 28px 56px);
    }
    .road {
        background:
            repeating-linear-gradient(90deg, #fde68a 0 48px, transparent 48px 96px) center / 100% 6px no-repeat,
            #374151;
    }
    .wheel {
        width: 5.5rem; height: 5.5rem; border-radius: 9999px;
        background: radial-gradient(circle, #d1d5db 0 22%, #4b5563 23% 32%, #111827 33% 100%);
        border: 5px solid #030712;
        box-shadow: 0 6px 0 rgba(0, 0, 0, .25);
    }
    .wheel::after {
        content: ""; position: absolute; inset: 22%; border-radius: 9999px;
        border: 4px dashed #9ca3af;
        animation: wheel-spin 1.2s linear infinite;
    }
    .bus-drive-in { animation: drive-in 1.4s cubic-bezier(.2, .8, .2, 1) both; }
    .bus-idle { animation: idle 2.4s ease-in-out 1.4s infinite; }
    .headlight { box-shadow: 0 0 18px 6px rgba(254, 240, 138, .9); }
    .cloud { position: absolute; background: #fff; border-radius: 9999px; opacity: .9; }
    .cloud::before, .cloud::after { content: ""; position: absolute; background: #fff; border-radius: 9999px; }
    .cloud::before { width: 55%; height: 160%; left: 15%; bottom: 20%; }
    .cloud::after { width: 40%; height: 130%; right: 12%; bottom: 25%; }
    .cloud-drift { animation: drift 40s linear infinite; }

    @keyframes wheel-spin { to { transform: rotate(360deg); } }
    @keyframes drive-in { from { transform: translateX(-110vw); } to { transform: translateX(0); } }
    @keyframes idle { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-3px); } }
    @keyframes drift { from { transform: translateX(-20vw); } to { transform: translateX(110vw); } }

    @media (prefers-reduced-motion: reduce) {
        .wheel::after, .bus-drive-in, .bus-idle, .cloud-drift { animation: none; }
    }
</style>
