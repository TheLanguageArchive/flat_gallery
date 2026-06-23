(function (Drupal, drupalSettings, once) {
  'use strict';

  var scriptPromises = {};

  function revealItem(root, item) {
    var thumbnails = root.querySelector('[data-flat-gallery-thumbnails]');
    if (!thumbnails) {
      return;
    }
    var containerRect = thumbnails.getBoundingClientRect();
    var itemRect = item.getBoundingClientRect();
    if (itemRect.top < containerRect.top) {
      thumbnails.scrollTop -= containerRect.top - itemRect.top;
    }
    else if (itemRect.bottom > containerRect.bottom) {
      thumbnails.scrollTop += itemRect.bottom - containerRect.bottom;
    }
    if (itemRect.left < containerRect.left) {
      thumbnails.scrollLeft -= containerRect.left - itemRect.left;
    }
    else if (itemRect.right > containerRect.right) {
      thumbnails.scrollLeft += itemRect.right - containerRect.right;
    }
  }

  function waitForGlobal(globalName) {
    return new Promise(function (resolve, reject) {
      var attempts = 0;
      var interval = window.setInterval(function () {
        if (window[globalName]) {
          window.clearInterval(interval);
          resolve();
        }
        else if (++attempts >= 400) {
          window.clearInterval(interval);
          reject(new Error(globalName + ' did not become available.'));
        }
      }, 25);
    });
  }

  function loadScript(url, globalName) {
    if (window[globalName]) {
      return Promise.resolve();
    }
    if (scriptPromises[globalName]) {
      return scriptPromises[globalName];
    }
    if (!url) {
      return Promise.reject(new Error(globalName + ' is not available and no script URL is configured.'));
    }
    var absoluteUrl = new URL(url, document.baseURI).href;
    var existing = Array.prototype.find.call(document.scripts, function (script) {
      return script.src === absoluteUrl;
    });
    if (existing) {
      scriptPromises[globalName] = waitForGlobal(globalName);
      return scriptPromises[globalName];
    }
    scriptPromises[globalName] = new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = url;
      script.onload = function () {
        waitForGlobal(globalName).then(resolve, reject);
      };
      script.onerror = reject;
      document.head.appendChild(script);
    });
    return scriptPromises[globalName];
  }

  function selectItem(root, index) {
    root.querySelectorAll('[data-flat-gallery-item]').forEach(function (item) {
      var active = Number(item.dataset.index) === index;
      item.classList.toggle('is-active', active);
      if (active) {
        window.requestAnimationFrame(function () {
          revealItem(root, item);
        });
      }
    });
  }

  function bindDivider(root, adapter) {
    var divider = root.querySelector('[data-flat-gallery-divider]');
    var thumbnails = root.querySelector('[data-flat-gallery-thumbnails]');
    if (!divider || !thumbnails) {
      return;
    }

    var minimumHeight = Number(divider.getAttribute('aria-valuemin')) || 120;
    var maximumHeight = function () {
      return Math.max(minimumHeight, Math.round(root.getBoundingClientRect().height - 320));
    };
    var setHeight = function (height) {
      var boundedHeight = Math.max(minimumHeight, Math.min(maximumHeight(), Math.round(height)));
      root.style.setProperty('--flat-gallery-thumbnail-height', boundedHeight + 'px');
      divider.setAttribute('aria-valuemax', maximumHeight());
      divider.setAttribute('aria-valuenow', boundedHeight);
      window.requestAnimationFrame(adapter.resize);
    };

    divider.addEventListener('pointerdown', function (event) {
      var startY = event.clientY;
      var startHeight = thumbnails.getBoundingClientRect().height;
      var selectedItem = root.querySelector('[data-flat-gallery-item].is-active');
      divider.classList.add('is-dragging');
      divider.setPointerCapture(event.pointerId);

      var move = function (moveEvent) {
        setHeight(startHeight + startY - moveEvent.clientY);
      };
      var stop = function () {
        divider.classList.remove('is-dragging');
        divider.removeEventListener('pointermove', move);
        divider.removeEventListener('pointerup', stop);
        divider.removeEventListener('pointercancel', stop);
        if (selectedItem) {
          selectedItem.focus({preventScroll: true});
        }
      };
      divider.addEventListener('pointermove', move);
      divider.addEventListener('pointerup', stop);
      divider.addEventListener('pointercancel', stop);
    });

    window.requestAnimationFrame(function () {
      var caption = root.querySelector('[data-flat-gallery-caption]');
      var gap = parseFloat(window.getComputedStyle(root).rowGap) || 0;
      var fixedHeight = divider.getBoundingClientRect().height +
        (caption ? caption.getBoundingClientRect().height : 0) +
        gap * 3;
      setHeight(root.getBoundingClientRect().height - window.innerHeight * 0.6 - fixedHeight);
    });
  }

  function renderCaption(root, item) {
    var caption = root.querySelector('[data-flat-gallery-caption]');
    caption.replaceChildren();
    var title = document.createElement('strong');
    title.textContent = item.label;
    caption.appendChild(title);
    item.descriptions.forEach(function (value) {
      var line = document.createElement('div');
      line.className = 'flat-gallery__description';
      line.textContent = value;
      caption.appendChild(line);
    });
  }

  function resetModalScroll(root) {
    var dialog = root.closest('.ui-dialog-content');
    if (dialog) {
      window.requestAnimationFrame(function () {
        dialog.scrollTop = 0;
      });
    }
  }

  function toggleGalleryFullScreen(root) {
    if (document.fullscreenElement) {
      return document.exitFullscreen();
    }
    if (root.requestFullscreen) {
      return root.requestFullscreen();
    }
    return Promise.resolve();
  }

  function openSeadragon(root, settings) {
    return loadScript(settings.openseadragonJsUrl, 'OpenSeadragon').then(function () {
      var element = root.querySelector('[data-flat-gallery-viewer]');
      var items = settings.items || [];
      var options = Object.assign({
        showNavigator: true,
        showRotationControl: true
      }, settings.openseadragonOptions || {}, {
        element: element,
        sequenceMode: items.length > 1,
        tileSources: items.map(function (item) {
          // Prefer IIIF tiled deep-zoom via the Cantaloupe info.json so large
          // sources are served as small region tiles per zoom level. Fall back
          // to a flat full image only when no info URL is configured.
          return item.infoUrl || {
            type: 'image',
            url: item.imageUrl
          };
        })
      });
      if (settings.openseadragonPrefixUrl) {
        options.prefixUrl = settings.openseadragonPrefixUrl;
      }
      var viewer = window.OpenSeadragon(options);
      viewer.addHandler('page', function (event) {
        selectItem(root, event.page);
        renderCaption(root, items[event.page]);
      });
      var adapter = {
        navigate: function (index) {
          viewer.goToPage(index);
        },
        resize: function () {
          viewer.viewport.resize(
            new window.OpenSeadragon.Point(element.clientWidth, element.clientHeight),
            true
          );
          viewer.viewport.goHome(true);
          viewer.forceRedraw();
        }
      };
      var interceptFullScreen = function (event) {
        event.preventDefaultAction = true;
        toggleGalleryFullScreen(root).catch(function (error) {
          window.console.error('FLAT Gallery fullscreen:', error);
        });
      };
      viewer.addHandler('pre-full-page', interceptFullScreen);
      viewer.addHandler('pre-full-screen', interceptFullScreen);
      document.addEventListener('fullscreenchange', function () {
        window.requestAnimationFrame(adapter.resize);
      });
      return adapter;
    });
  }

  function mirador(root, settings) {
    return loadScript(settings.miradorJsUrl, 'Mirador').then(function () {
      var element = root.querySelector('[data-flat-gallery-viewer]');
      element.id = element.id || 'flat-gallery-mirador-' + Math.random().toString(36).slice(2);
      function navigate(index) {
        element.replaceChildren();
        var options = Object.assign({
          workspaceControlPanel: {enabled: false}
        }, settings.miradorOptions || {}, {
          id: element.id,
          windows: [{
            manifestId: root.dataset.manifestUrl,
            canvasId: settings.items[index].canvasId
          }]
        });
        if (options.selectedTheme === 'system') {
          options.selectedTheme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
        }
        window.Mirador.viewer(options, window.miradorPlugins || {});
      }
      navigate(0);
      return {
        navigate: navigate,
        resize: function () {
          window.dispatchEvent(new Event('resize'));
        }
      };
    });
  }

  function bindGrid(root, items, adapter) {
    var buttons = Array.from(root.querySelectorAll('[data-flat-gallery-item]'));
    var navigate = function (index, focus) {
      var boundedIndex = Math.max(0, Math.min(items.length - 1, index));
      selectItem(root, boundedIndex);
      renderCaption(root, items[boundedIndex]);
      adapter.navigate(boundedIndex);
      if (focus) {
        buttons[boundedIndex].focus();
      }
    };
    buttons.forEach(function (item) {
      item.addEventListener('click', function () {
        navigate(Number(item.dataset.index), true);
      });
      item.addEventListener('keydown', function (event) {
        var grid = root.querySelector('.flat-gallery__grid');
        var columns = grid ? window.getComputedStyle(grid).gridTemplateColumns.split(' ').length : 1;
        var direction = event.key === 'ArrowLeft' ? -1 :
          event.key === 'ArrowRight' ? 1 :
            event.key === 'ArrowUp' ? -columns :
              event.key === 'ArrowDown' ? columns : 0;
        if (direction) {
          event.preventDefault();
          var targetIndex = Number(item.dataset.index) + direction;
          if (targetIndex >= 0 && targetIndex < items.length) {
            navigate(targetIndex, true);
          }
        }
      });
    });
  }

  Drupal.behaviors.flatGallery = {
    attach: function (context) {
      var roots = once('flat-gallery', '[data-flat-gallery]', context);
      if (context.matches && context.matches('[data-flat-gallery]')) {
        roots = roots.concat(once('flat-gallery', context));
      }
      roots.forEach(function (root) {
        var settings = drupalSettings.flatGallery || {};
        var viewer = root.dataset.viewer === 'mirador' ? mirador(root, settings) : openSeadragon(root, settings);
        viewer.then(function (adapter) {
          bindDivider(root, adapter);
          renderCaption(root, settings.items[0]);
          bindGrid(root, settings.items, adapter);
          resetModalScroll(root);
        }).catch(function (error) {
          var viewer = root.querySelector('[data-flat-gallery-viewer]');
          viewer.textContent = Drupal.t('The configured image viewer could not be loaded.');
          window.console.error('FLAT Gallery:', error);
        });
      });
    }
  };
})(Drupal, drupalSettings, once);
