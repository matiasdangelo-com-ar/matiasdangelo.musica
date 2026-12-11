(() => {
  'use strict';
  const resetForm = document.getElementById('resetStatsForm');
  if (resetForm) {
    resetForm.addEventListener('submit', (e) => {
      if (!window.confirm('¿Seguro que querés reiniciar el contador a cero?')) {
        e.preventDefault();
      }
    });
  }
})();
