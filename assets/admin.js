document.addEventListener('DOMContentLoaded', () => {
  if (document.body.hasAttribute('data-protected-page')) {
    const csrfToken = document.querySelector('input[name="csrf_token"]')?.value || '';
    let lastHeartbeat = 0;
    const recordStaffActivity = () => {
      if (!csrfToken || document.visibilityState === 'hidden' || Date.now() - lastHeartbeat < 60_000) return;
      lastHeartbeat = Date.now();
      fetch('session-heartbeat.php', {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        keepalive: true,
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ csrf_token: csrfToken }),
      }).then((response) => {
        if (response.status === 401 || response.status === 403) {
          window.location.assign(document.body.dataset.loginUrl || 'staff-login');
        }
      }).catch(() => {});
    };
    ['pointerdown', 'keydown', 'touchstart', 'input', 'change'].forEach((eventName) => {
      document.addEventListener(eventName, recordStaffActivity, { capture: true, passive: true });
    });
    window.addEventListener('scroll', recordStaffActivity, { passive: true });
  }

  const protectedAdminBrand = document.querySelector('body[data-protected-page] .admin-brand');
  if (protectedAdminBrand) {
    protectedAdminBrand.removeAttribute('href');
    protectedAdminBrand.removeAttribute('aria-label');
    protectedAdminBrand.setAttribute('aria-disabled', 'true');
    protectedAdminBrand.setAttribute('tabindex', '-1');
    protectedAdminBrand.addEventListener('click', event => event.preventDefault());
  }

  const legacySkuField = document.querySelector('input[name="sku"]');
  if (legacySkuField) {
    const legacySkuLabel = legacySkuField.previousElementSibling;
    legacySkuField.required = false;
    legacySkuField.disabled = true;
    legacySkuField.hidden = true;
    if (legacySkuLabel?.tagName === 'LABEL') legacySkuLabel.hidden = true;
  }

  const productForm = document.querySelector('input[name="action"][value="product"]')?.closest('form');
  if (productForm) {
    productForm.enctype = 'multipart/form-data';
    const productNameField = productForm.querySelector('input[name="name"]');
    const productNameLabel = productNameField?.previousElementSibling;
    if (productNameField) {
      productNameField.required = false;
      productNameField.disabled = true;
      productNameField.hidden = true;
    }
    if (productNameLabel?.tagName === 'LABEL') productNameLabel.hidden = true;

    const categorySelect = productForm.querySelector('select[name="category_id"]');
    if (categorySelect && !productForm.querySelector('[name="gender"]')) {
      const genderLabel = document.createElement('label');
      genderLabel.textContent = 'Intended for';
      const genderSelect = document.createElement('select');
      genderSelect.name = 'gender';
      genderSelect.innerHTML = '<option value="all">All students</option><option value="girls">Girls</option><option value="boys">Boys</option>';
      categorySelect.insertAdjacentElement('afterend', genderSelect);
      genderSelect.insertAdjacentElement('beforebegin', genderLabel);

      const updateGenderField = () => {
        const categoryName = categorySelect.options[categorySelect.selectedIndex]?.textContent.trim().toLowerCase() || '';
        const isUniform = categoryName.includes('uniform');
        genderLabel.hidden = !isUniform;
        genderSelect.hidden = !isUniform;
        genderSelect.disabled = !isUniform;
        if (!isUniform) genderSelect.value = 'all';
      };
      categorySelect.addEventListener('change', updateGenderField);
      updateGenderField();
    }

    if (categorySelect) {
      const academicLevel = productForm.querySelector('select[name="academic_level"]');
      const academicLabel = academicLevel?.previousElementSibling;
      const sizeField = productForm.querySelector('input[name="size"]');
      const sizeLabel = sizeField?.previousElementSibling;
      const updateBookFields = () => {
        const categoryName = categorySelect.options[categorySelect.selectedIndex]?.textContent.trim().toLowerCase() || '';
        const isBook = categoryName.includes('book');
        if (academicLevel) {
          academicLevel.hidden = isBook;
          academicLevel.disabled = isBook;
          if (isBook) academicLevel.value = 'all';
        }
        if (academicLabel?.tagName === 'LABEL') academicLabel.hidden = isBook;
        if (sizeField) {
          sizeField.hidden = isBook;
          sizeField.disabled = isBook;
          if (isBook) sizeField.value = '';
        }
        if (sizeLabel?.tagName === 'LABEL') sizeLabel.hidden = isBook;
      };
      categorySelect.addEventListener('change', updateBookFields);
      updateBookFields();
    }

    const descriptionField = productForm.querySelector('textarea[name="description"]');
    if (descriptionField && !productForm.querySelector('[name="product_image"]')) {
      const pictureLabel = document.createElement('label');
      pictureLabel.textContent = 'Product picture';
      const upload = document.createElement('div');
      upload.className = 'product-picture-upload';
      upload.innerHTML = '<input id="productPicture" type="file" name="product_image" accept="image/jpeg,image/png,image/webp"><label class="picture-button" for="productPicture"><i class="bx bx-image-add"></i><span>Choose picture</span></label><div class="picture-preview" hidden><img alt="Product picture preview"><button type="button" aria-label="Remove selected picture"><i class="bx bx-x"></i></button></div><small>JPG, PNG, or WebP · Maximum 5 MB</small>';
      descriptionField.insertAdjacentElement('afterend', pictureLabel);
      pictureLabel.insertAdjacentElement('afterend', upload);
      const fileInput = upload.querySelector('input');
      const buttonText = upload.querySelector('.picture-button span');
      const preview = upload.querySelector('.picture-preview');
      const previewImage = preview.querySelector('img');
      const clearPicture = preview.querySelector('button');
      const resetPicture = () => {
        fileInput.value = '';
        previewImage.removeAttribute('src');
        preview.hidden = true;
        buttonText.textContent = 'Choose picture';
      };
      fileInput.addEventListener('change', () => {
        const file = fileInput.files?.[0];
        if (!file) return resetPicture();
        if (file.size > 5 * 1024 * 1024) {
          window.alert('Please choose a picture that is 5 MB or smaller.');
          return resetPicture();
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
          window.alert('Please choose a JPG, PNG, or WebP picture.');
          return resetPicture();
        }
        buttonText.textContent = file.name;
        const reader = new FileReader();
        reader.addEventListener('load', () => {
          previewImage.src = String(reader.result);
          preview.hidden = false;
        });
        reader.readAsDataURL(file);
      });
      clearPicture.addEventListener('click', resetPicture);
    }
  }

  const button = document.querySelector('[data-menu]');
  const sidebar = document.querySelector('[data-sidebar]');
  button?.addEventListener('click', () => sidebar?.classList.toggle('open'));

  document.querySelectorAll('.dashboard-recent tbody tr').forEach((row) => {
    const voucherCell = row.querySelector('td');
    const voucherCode = voucherCell?.textContent.trim() || '';
    if (!voucherCell || !voucherCode || voucherCell.querySelector('a')) return;
    const orderLink = document.createElement('a');
    orderLink.href = `manage?view=reservations&code=${encodeURIComponent(voucherCode)}#reservation-detail`;
    orderLink.setAttribute('aria-label', `Open order ${voucherCode}`);
    const voucherLabel = document.createElement('strong');
    voucherLabel.textContent = voucherCode;
    orderLink.append(voucherLabel);
    voucherCell.replaceChildren(orderLink);
  });

  const reservationsPanel = document.querySelector('.reservations-panel');
  const reservationRows = [...document.querySelectorAll('.reservations-table tbody tr')];
  const hasReservationRows = reservationRows.some((row) => row.querySelector('.reservation-action'));
  if (reservationsPanel && hasReservationRows) {
    const studentHeader = [...reservationsPanel.querySelectorAll('.reservations-table thead th')]
      .find((cell) => cell.textContent.trim().toLowerCase() === 'student');
    if (studentHeader) {
      const productsHeader = document.createElement('th');
      productsHeader.textContent = 'Products';
      studentHeader.insertAdjacentElement('afterend', productsHeader);
    }
    reservationRows.forEach((row, index) => {
      row.dataset.originalOrder = String(index);
      if (row.querySelector('.reservation-action')) {
        const productsCell = document.createElement('td');
        productsCell.dataset.label = 'Products';
        const productList = document.createElement('div');
        productList.className = 'admin-order-items';
        let orderedItems = [];
        try { orderedItems = JSON.parse(row.dataset.items || '[]'); } catch (error) { orderedItems = []; }
        orderedItems.forEach((item) => {
          const itemLine = document.createElement('div');
          itemLine.className = 'admin-order-item-line';
          if (item.image_path) {
            const image = document.createElement('img');
            image.className = 'admin-order-item-image';
            image.src = item.image_path;
            image.alt = item.product_name || 'Ordered product';
            image.loading = 'lazy';
            image.addEventListener('error', () => image.remove(), { once: true });
            itemLine.append(image);
          }
          const itemText = document.createElement('span');
          const itemName = document.createElement('strong');
          itemName.textContent = item.product_name || 'Product';
          const itemMeta = document.createElement('small');
          itemMeta.textContent = [item.variant_name, `Qty ${item.quantity}`].filter(Boolean).join(' · ');
          itemText.append(itemName, itemMeta);
          itemLine.append(itemText);
          productList.append(itemLine);
        });
        productsCell.append(productList);
        const studentCell = row.querySelector('[data-label="Student"]');
        studentCell?.insertAdjacentElement('afterend', productsCell);
      }
      const voucherCell = row.querySelector('[data-label="Voucher"]');
      const orderId = row.querySelector('.reservation-action [name="id"]')?.value;
      const voucherCode = voucherCell?.textContent.trim() || '';
      if (voucherCell && orderId && voucherCode && !voucherCell.querySelector('a')) {
        const orderLink = document.createElement('a');
        orderLink.href = `manage?view=reservations&order=${encodeURIComponent(orderId)}#reservation-detail`;
        orderLink.setAttribute('aria-label', `Open order ${voucherCode}`);
        const voucherLabel = document.createElement('strong');
        voucherLabel.textContent = voucherCode;
        orderLink.append(voucherLabel);
        voucherCell.replaceChildren(orderLink);
      }
      const terminal = row.querySelector('.badge.cancelled, .badge.claimed');
      const select = row.querySelector('.reservation-action select');
      const save = row.querySelector('.reservation-action button');
      const cancelFields = row.querySelector('[data-cancel-fields]');
      cancelFields?.remove();
      const reservationForm = row.querySelector('.reservation-action');
      const claimCodeField = document.createElement('input');
      claimCodeField.type = 'hidden';
      claimCodeField.name = 'claim_confirmation_code';
      claimCodeField.value = voucherCode.replace(/\s+/g, '').toUpperCase();
      reservationForm?.append(claimCodeField);
      reservationForm?.addEventListener('submit', () => {
        if (select?.value === 'claimed') claimCodeField.value = voucherCode.replace(/\s+/g, '').toUpperCase();
      });
      const currentStatus = terminal?.classList.contains('ready')
        ? 'ready'
        : (row.querySelector('.badge')?.textContent.trim().toLowerCase() || 'pending');
      if (select) {
        const optionFor = (value) => [...select.options].find((option) => option.value === value);
        const pendingOption = optionFor('pending');
        const processingOption = optionFor('processing');
        const cancelledOption = optionFor('cancelled');
        if (['processing', 'ready'].includes(currentStatus) && pendingOption) pendingOption.disabled = true;
        if (currentStatus === 'ready') {
          if (processingOption) processingOption.disabled = true;
          if (cancelledOption) cancelledOption.disabled = true;
        }
      }
      if (select && !terminal && currentStatus !== 'ready') {
        const cancelledOption = [...select.options].find((option) => option.value === 'cancelled');
        cancelledOption?.remove();
        const cancelButton = document.createElement('button');
        cancelButton.type = 'button';
        cancelButton.className = 'reservation-cancel-button';
        cancelButton.innerHTML = '<i class="bx bx-x-circle"></i> Cancel order';
        cancelButton.addEventListener('click', () => {
          if (!window.confirm('Cancel this reservation?')) return;
          select.add(new Option('cancelled', 'cancelled'));
          select.value = 'cancelled';
          reservationForm?.requestSubmit();
        });
        reservationForm?.append(cancelButton);
      }
      if (select && currentStatus === 'ready') {
        const claimedButton = document.createElement('button');
        claimedButton.type = 'button';
        claimedButton.className = 'reservation-claim-button';
        claimedButton.innerHTML = '<i class="bx bx-check-circle"></i> Mark as claimed';
        claimedButton.addEventListener('click', () => {
          if (!window.confirm('Confirm that this order has been claimed by the student?')) return;
          const claimCode = reservationForm?.querySelector('[name="claim_confirmation_code"]');
          if (claimCode) claimCode.value = voucherCode;
          select.value = 'claimed';
          reservationForm?.requestSubmit();
        });
        reservationForm?.append(claimedButton);
      }
      if (!terminal) return;
      if (select) select.disabled = true;
      if (save) {
        save.disabled = true;
        save.innerHTML = '<i class="bx bx-lock"></i> Locked';
      }
      row.querySelector('.reservation-action')?.classList.add('is-locked');
    });

    const toolbar = document.createElement('div');
    toolbar.className = 'reservation-tools';
    toolbar.innerHTML = '<label class="reservation-search"><i class="bx bx-search"></i><input type="search" placeholder="Search voucher or student" aria-label="Search reservations"></label><label class="reservation-status-select"><span>Status</span><select data-reservation-status><option value="all">All statuses</option><option value="pending">Pending</option><option value="processing">Processing</option><option value="ready">Ready</option><option value="claimed">Claimed</option><option value="cancelled">Cancelled</option></select></label><label><span>Sort by</span><select data-reservation-sort><option value="newest">Newest first</option><option value="oldest">Oldest first</option><option value="total-high">Highest total</option><option value="total-low">Lowest total</option><option value="student">Student A–Z</option></select></label>';
    reservationsPanel.querySelector('.data-view-heading')?.insertAdjacentElement('afterend', toolbar);
    const search = toolbar.querySelector('input');
    search.placeholder = 'Enter voucher code or search student';
    const status = toolbar.querySelector('[data-reservation-status]');
    const sort = toolbar.querySelector('[data-reservation-sort]');
    const tbody = reservationsPanel.querySelector('tbody');
    const counter = reservationsPanel.querySelector('.data-count');
    const statusOrder = ['all', 'pending', 'processing', 'ready', 'claimed', 'cancelled'];
    const statusLabels = { all: 'All', pending: 'Pending', processing: 'Processing', ready: 'Ready', claimed: 'Claimed', cancelled: 'Cancelled' };
    const statusCounts = reservationRows.reduce((counts, row) => {
      const rowStatus = row.querySelector('.badge')?.textContent.trim().toLowerCase() || '';
      counts[rowStatus] = (counts[rowStatus] || 0) + 1;
      return counts;
    }, {});
    const statusTabs = document.createElement('div');
    statusTabs.className = 'reservation-status-tabs';
    statusTabs.setAttribute('aria-label', 'Filter reservations by status');
    statusTabs.innerHTML = statusOrder.map((value) => {
      const count = value === 'all' ? reservationRows.length : (statusCounts[value] || 0);
      return `<button type="button" data-status-tab="${value}" class="${value === 'all' ? 'active' : ''}"><span>${statusLabels[value]}</span><b>${count}</b></button>`;
    }).join('');
    counter?.replaceWith(statusTabs);
    const lookup = document.createElement('section');
    lookup.className = 'reservation-lookup';
    lookup.id = 'reservation-detail';
    lookup.hidden = true;
    reservationsPanel.querySelector('.table-wrap')?.insertAdjacentElement('beforebegin', lookup);
    const empty = document.createElement('p');
    empty.className = 'reservation-empty';
    empty.textContent = 'No reservations match your search or filter.';
    empty.hidden = true;
    reservationsPanel.querySelector('.table-wrap')?.insertAdjacentElement('afterend', empty);

    const cellText = (row, label) => row.querySelector(`[data-label="${label}"]`)?.textContent.trim() || '';
    const applyReservations = () => {
      const query = search.value.trim().toLowerCase();
      const selectedStatus = status.value;
      const sorted = [...reservationRows].sort((a, b) => {
        if (sort.value === 'oldest') return Date.parse(cellText(a, 'Created')) - Date.parse(cellText(b, 'Created'));
        if (sort.value === 'total-high' || sort.value === 'total-low') {
          const amount = row => Number(cellText(row, 'Total').replace(/[^0-9.]/g, '')) || 0;
          return sort.value === 'total-high' ? amount(b) - amount(a) : amount(a) - amount(b);
        }
        if (sort.value === 'student') return cellText(a, 'Student').localeCompare(cellText(b, 'Student'));
        return Date.parse(cellText(b, 'Created')) - Date.parse(cellText(a, 'Created'));
      });
      sorted.forEach(row => tbody.appendChild(row));
      let visible = 0;
      reservationRows.forEach(row => {
        const rowStatus = row.querySelector('.badge')?.textContent.trim().toLowerCase() || '';
        const searchable = `${cellText(row, 'Voucher')} ${cellText(row, 'Student')}`.toLowerCase();
        const matches = searchable.includes(query) && (selectedStatus === 'all' || rowStatus === selectedStatus);
        row.hidden = !matches;
        if (matches) visible += 1;
      });
      statusTabs.querySelectorAll('[data-status-tab]').forEach((tab) => {
        tab.classList.toggle('active', tab.dataset.statusTab === selectedStatus);
      });
      empty.hidden = visible !== 0;
      const codeMatches = query ? reservationRows.filter((row) => cellText(row, 'Voucher').toLowerCase().includes(query)) : [];
      const exactMatch = codeMatches.find((row) => cellText(row, 'Voucher').toLowerCase() === query);
      const match = exactMatch
        || codeMatches.find((row) => !row.hidden)
        || codeMatches[0];
      lookup.replaceChildren();
      lookup.hidden = !query;
      if (query && match) {
        const title = document.createElement('h3');
        title.textContent = `Voucher ${cellText(match, 'Voucher')}`;
        const summary = document.createElement('p');
        summary.className = 'reservation-lookup-summary';
        summary.textContent = `${cellText(match, 'Student')} · ${match.dataset.schoolYear || 'School year not recorded'} · Created ${match.dataset.created || ''} · ${cellText(match, 'Status')}`;
        lookup.append(title, summary);
        if (!exactMatch) {
          const exactCodeHint = document.createElement('p');
          exactCodeHint.className = 'reservation-lookup-summary';
          exactCodeHint.textContent = 'Enter the full voucher code to enable the claim action.';
          lookup.append(exactCodeHint);
        }
        const merchandise = document.createElement('div');
        merchandise.className = 'reservation-lookup-items';
        let items = [];
        try { items = JSON.parse(match.dataset.items || '[]'); } catch (error) { items = []; }
        if (!items.length) {
          const noItems = document.createElement('p');
          noItems.textContent = 'No merchandise details are attached to this reservation.';
          merchandise.append(noItems);
        } else {
          items.forEach((item) => {
            const itemLine = document.createElement('article');
            if (item.image_path) {
              const image = document.createElement('img');
              image.className = 'reservation-item-image';
              image.src = item.image_path;
              image.alt = '';
              image.loading = 'lazy';
              image.addEventListener('error', () => image.remove(), { once: true });
              itemLine.append(image);
            }
            const name = document.createElement('strong');
            name.textContent = item.product_name || 'Item';
            const variant = document.createElement('span');
            variant.textContent = [item.variant_name, `Qty ${item.quantity}`, `₱${Number(item.subtotal).toFixed(2)}`].filter(Boolean).join(' · ');
            itemLine.append(name, variant);
            merchandise.append(itemLine);
          });
        }
        lookup.append(merchandise);
        if (match.dataset.cancelReason) {
          const reason = document.createElement('p');
          reason.className = 'reservation-cancel-reason';
          reason.textContent = `Cancellation reason: ${match.dataset.cancelReason}`;
          lookup.append(reason);
        }
        const reservationForm = match.querySelector('.reservation-action');
        const markClaimed = document.createElement('button');
        markClaimed.type = 'button';
        markClaimed.className = 'reservation-mark-claimed';
        markClaimed.textContent = cellText(match, 'Status').toLowerCase() === 'claimed' ? 'Already claimed' : 'Mark as claimed';
        markClaimed.disabled = !reservationForm || !exactMatch || ['claimed', 'cancelled'].includes(cellText(match, 'Status').toLowerCase());
        markClaimed.addEventListener('click', () => {
          const select = reservationForm?.querySelector('select[name="status"]');
          if (!select || !reservationForm) return;
          const confirmationCodeField = reservationForm.querySelector('[name="claim_confirmation_code"]');
          if (confirmationCodeField) confirmationCodeField.value = cellText(match, 'Voucher');
          select.value = 'claimed';
          select.dispatchEvent(new Event('change', { bubbles: true }));
          reservationForm.requestSubmit();
        });
        lookup.append(markClaimed);
      } else if (query) {
        const noMatch = document.createElement('p');
        noMatch.className = 'reservation-lookup-no-match';
        noMatch.textContent = 'No voucher code found. Check the code and try again.';
        lookup.append(noMatch);
      }
    };
    statusTabs.addEventListener('click', (event) => {
      const tab = event.target.closest('[data-status-tab]');
      if (!tab) return;
      status.value = tab.dataset.statusTab;
      applyReservations();
    });
    search.addEventListener('input', applyReservations);
    status.addEventListener('change', applyReservations);
    sort.addEventListener('change', applyReservations);
    const currentParams = new URLSearchParams(window.location.search);
    const requestedOrderId = currentParams.get('order');
    const requestedOrderCode = currentParams.get('code')?.toLowerCase();
    if (requestedOrderId || requestedOrderCode) {
      const requestedOrder = reservationRows.find((row) =>
        (requestedOrderId && row.querySelector('.reservation-action [name="id"]')?.value === requestedOrderId)
        || (requestedOrderCode && cellText(row, 'Voucher').toLowerCase() === requestedOrderCode)
      );
      if (requestedOrder) {
        search.value = cellText(requestedOrder, 'Voucher');
        applyReservations();
        lookup.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
  }

  const productTabs = document.querySelector('[data-product-admin-tabs]');
  if (productTabs) {
    const panels = [...document.querySelectorAll('[data-product-admin-panel]')];
    productTabs.addEventListener('click', (event) => {
      const tab = event.target.closest('[data-product-admin-tab]');
      if (!tab) return;
      productTabs.querySelectorAll('[data-product-admin-tab]').forEach((button) => {
        const active = button === tab;
        button.classList.toggle('active', active);
        button.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      panels.forEach((panel) => { panel.hidden = panel.dataset.productAdminPanel !== tab.dataset.productAdminTab; });
    });
  }

  const categoryTabs = document.querySelector('[data-product-category-tabs]');
  const productRows = [...document.querySelectorAll('[data-admin-product-row]')];
  categoryTabs?.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-product-category]');
    if (!tab) return;
    categoryTabs.querySelectorAll('[data-product-category]').forEach((button) => button.classList.toggle('active', button === tab));
    productRows.forEach((row) => { row.hidden = tab.dataset.productCategory !== 'all' && row.dataset.productCategory !== tab.dataset.productCategory; });
  });

  const userSearch = document.querySelector('[data-user-search]');
  const userRows = [...document.querySelectorAll('[data-user-row]')];
  const emptyMessage = document.querySelector('[data-user-empty]');
  const userDirectoryHead = document.querySelector('.user-directory-head>div');
  if (userDirectoryHead) {
    const cleanupNote = document.createElement('small');
    cleanupNote.className = 'account-cleanup-note';
    cleanupNote.innerHTML = '<i class="bx bx-time-five"></i> Accounts with no login activity and no reservations are deleted after 6 months.';
    userDirectoryHead.appendChild(cleanupNote);
  }
  userSearch?.addEventListener('input', () => {
    const query = userSearch.value.trim().toLowerCase();
    let visible = 0;
    userRows.forEach(row => {
      const matches = (row.dataset.search || '').includes(query);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    if (emptyMessage) emptyMessage.hidden = visible !== 0;
  });

  const inventorySearch = document.querySelector('[data-inventory-search]');
  const inventoryGroups = [...document.querySelectorAll('[data-inventory-group]')];
  const inventoryEmpty = document.querySelector('[data-inventory-search-empty]');
  const inventoryCount = document.querySelector('[data-inventory-search-count]');
  const inventoryClear = document.querySelector('[data-inventory-search-clear]');
  if (inventorySearch) {
    inventorySearch.placeholder = 'Search product, category, or size';
    inventorySearch.setAttribute('aria-label', 'Search inventory by product, category, or size');
  }
  const inventoryEmptyHelp = inventoryEmpty?.querySelector('p');
  if (inventoryEmptyHelp) inventoryEmptyHelp.textContent = 'Try a different product name, category, or size.';
  const filterInventory = () => {
    if (!inventorySearch) return;
    const query = inventorySearch.value.trim().toLowerCase();
    let visible = 0;
    inventoryGroups.forEach(group => {
      const matches = (group.dataset.search || '').includes(query);
      group.hidden = !matches;
      if (matches) {
        visible += 1;
        if (query) group.open = true;
      }
    });
    if (inventoryEmpty) inventoryEmpty.hidden = visible !== 0;
    if (inventoryCount) inventoryCount.textContent = `${visible} ${visible === 1 ? 'product' : 'products'}`;
    if (inventoryClear) inventoryClear.hidden = query === '';
  };
  inventorySearch?.addEventListener('input', filterInventory);
  inventoryClear?.addEventListener('click', () => {
    if (!inventorySearch) return;
    inventorySearch.value = '';
    filterInventory();
    inventorySearch.focus();
  });

  const logoutForm = document.querySelector('[data-admin-logout-form]');
  const logoutModal = document.querySelector('[data-admin-logout-modal]');
  const cancelLogout = logoutModal?.querySelector('[data-admin-logout-cancel]');
  const confirmLogout = logoutModal?.querySelector('[data-admin-logout-confirm]');

  const closeLogoutModal = () => {
    if (!logoutModal) return;
    logoutModal.hidden = true;
    logoutForm?.querySelector('button[type="submit"]')?.focus();
  };

  logoutForm?.addEventListener('submit', (event) => {
    if (logoutForm.dataset.confirmed === 'true' || !logoutModal) return;
    event.preventDefault();
    logoutModal.hidden = false;
    cancelLogout?.focus();
  });
  cancelLogout?.addEventListener('click', closeLogoutModal);
  confirmLogout?.addEventListener('click', () => {
    if (!logoutForm) return;
    logoutForm.dataset.confirmed = 'true';
    logoutForm.requestSubmit();
  });
  logoutModal?.addEventListener('click', (event) => {
    if (event.target === logoutModal) closeLogoutModal();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && logoutModal && !logoutModal.hidden) closeLogoutModal();
  });
});

window.addEventListener('pageshow', (event) => {
  if (document.body.hasAttribute('data-protected-page') && event.persisted) {
    window.location.reload();
  }
});
