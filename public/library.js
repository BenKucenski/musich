'use strict';

const organizer = document.querySelector('#organizer');
const organizeForm = document.querySelector('#organize-form');
const folderMenu = document.querySelector('#folder-menu');
let draggedItem = null;

function restoreMode() {
    try {
        const mode = sessionStorage.getItem('musich:organizer-mode');
        if (mode === 'copy' || mode === 'move') organizeForm.elements.action.value = mode;
    } catch {
        // The toggle still works when browser storage is blocked.
    }
}

restoreMode();
organizeForm.addEventListener('change', () => {
    try {
        sessionStorage.setItem('musich:organizer-mode', organizeForm.elements.action.value);
    } catch {
        // The toggle still works when browser storage is blocked.
    }
});

function submitOrganization(source, destination) {
    document.querySelector('#organize-source').value = source;
    document.querySelector('#organize-destination').value = destination;
    organizeForm.requestSubmit();
}

organizer.addEventListener('dragstart', event => {
    const item = event.target.closest('[data-item]');
    if (!item) return;
    draggedItem = item.dataset.item;
    event.dataTransfer.effectAllowed = 'copyMove';
    event.dataTransfer.setData('text/plain', draggedItem);
});
organizer.addEventListener('dragend', () => {
    draggedItem = null;
    organizer.querySelector('.drop-target')?.classList.remove('drop-target');
});
organizer.addEventListener('dragover', event => {
    const folder = event.target.closest('[data-folder]');
    if (draggedItem === null || !folder) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = organizeForm.elements.action.value === 'move' ? 'move' : 'copy';
    organizer.querySelector('.drop-target')?.classList.remove('drop-target');
    folder.classList.add('drop-target');
});
organizer.addEventListener('dragleave', event => {
    const folder = event.target.closest('[data-folder]');
    if (folder && !folder.contains(event.relatedTarget)) folder.classList.remove('drop-target');
});
organizer.addEventListener('drop', event => {
    const folder = event.target.closest('[data-folder]');
    if (draggedItem === null || !folder) return;
    event.preventDefault();
    submitOrganization(draggedItem, folder.dataset.folder);
});
organizer.addEventListener('contextmenu', event => {
    const folder = event.target.closest('[data-album]');
    if (!folder) return;
    event.preventDefault();
    const link = document.querySelector('#folder-album-link');
    link.href = folder.dataset.album;
    folderMenu.showPopover();
    folderMenu.style.left = Math.max(0, Math.min(event.clientX, innerWidth - folderMenu.offsetWidth)) + 'px';
    folderMenu.style.top = Math.max(0, Math.min(event.clientY, innerHeight - folderMenu.offsetHeight)) + 'px';
    link.focus();
});
document.querySelector('#organize-apply').addEventListener('click', () => {
    const source = document.querySelector('#organize-picker').value;
    if (source !== '') submitOrganization(source, document.querySelector('#organize-target').value);
});
