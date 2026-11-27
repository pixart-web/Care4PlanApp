// Restoring a listed copy asks for the word RESTAURAR after the usual confirmation.
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-restore-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (event.defaultPrevented) return;
      const word = window.prompt('Para confirmar o restauro, escreva RESTAURAR');
      if ((word || '').trim() !== 'RESTAURAR') { event.preventDefault(); return; }
      form.elements.confirm_word.value = 'RESTAURAR';
    });
  });
});
