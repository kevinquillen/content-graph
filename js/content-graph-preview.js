(function (Drupal, drupalSettings, once) {
  Drupal.behaviors.contentGraphPreview = {
    attach(context) {
      const previews = drupalSettings.contentGraphPreview || {};
      Object.keys(previews).forEach((id) => {
        once('content-graph-preview', `#${id}`, context).forEach((element) => {
          const config = previews[id];
          if (config && config.closureUrl) {
            // Lazy-load: page rendered a small shell; fetch the closure
            // JSON via XHR so the page itself stays tiny and the
            // browser can cache the heavy payload with ETag.
            lazyLoadClosure(element, config);
          }
          else {
            // Backward-compat: legacy callers that embed the data
            // directly in drupalSettings still render synchronously.
            renderGraph(element, config);
          }
        });
      });
    },
  };

  function lazyLoadClosure(element, config) {
    const mode = config.mode || 'graph';
    showLoading(element, mode);
    fetch(config.closureUrl, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
      })
      .then((data) => {
        if (mode === 'json') {
          element.textContent = JSON.stringify(data, null, 2);
        }
        else {
          renderGraph(element, data);
          renderSummary(element, data);
        }
      })
      .catch((error) => {
        showError(element, mode, error);
      });
  }

  function showLoading(element, mode) {
    if (mode === 'json') {
      element.textContent = Drupal.t('Loading closure JSON…');
      return;
    }
    element.innerHTML = '';
    const loading = document.createElement('div');
    loading.className = 'content-graph-preview__loading';
    loading.textContent = Drupal.t('Loading graph…');
    element.appendChild(loading);
  }

  function showError(element, mode, error) {
    const message = Drupal.t('Failed to load: @msg', { '@msg': error.message });
    if (mode === 'json') {
      element.textContent = JSON.stringify({ error: error.message }, null, 2);
      return;
    }
    element.innerHTML = '';
    const div = document.createElement('div');
    div.className = 'content-graph-preview__error';
    div.textContent = message;
    element.appendChild(div);
  }

  /**
   * Renders the entity/edge counts beside the graph canvas. Uses the
   * sibling [data-cg-summary] container in the page shell when present.
   */
  function renderSummary(graphElement, data) {
    const wrapper = graphElement.closest('.content-graph-preview');
    if (!wrapper) {
      return;
    }
    const summary = wrapper.querySelector('[data-cg-summary]');
    if (!summary) {
      return;
    }
    summary.innerHTML = '';
    const list = document.createElement('ul');
    list.className = 'content-graph-preview__summary-list';
    [
      `${(data.nodes || []).length} ${Drupal.t('entities')}`,
      `${(data.edges || []).length} ${Drupal.t('edges')}`,
    ].forEach((text) => {
      const li = document.createElement('li');
      li.textContent = text;
      list.appendChild(li);
    });
    summary.appendChild(list);
  }

  function renderGraph(element, graph) {
    if (window.cytoscape) {
      renderCytoscape(element, graph);
      return;
    }
    renderSvg(element, graph);
  }

  function renderCytoscape(element, graph) {
    element.innerHTML = '';
    const elements = [];
    const typesPresent = new Set();
    const rootId = graph.root && graph.root.id ? graph.root.id : null;
    graph.nodes.forEach((node) => {
      typesPresent.add(node.type);
      elements.push({
        data: {
          id: node.id,
          label: node.label,
          type: node.type,
          drupalId: node.drupalId || null,
          graphUrl: node.graphUrl || null,
          missing: node.missing,
          isRoot: node.id === rootId,
          // Followable iff the server gave us a routable URL for this
          // entity and the node isn't the current root.
          followable: !node.missing && !!node.graphUrl && node.id !== rootId,
        },
        classes: [
          node.missing ? 'missing' : '',
          node.id === rootId ? 'is-root' : '',
        ].filter(Boolean).join(' '),
      });
    });
    graph.edges.forEach((edge, index) => {
      elements.push({
        data: {
          id: `edge-${index}`,
          source: edge.source,
          target: edge.target,
          label: edge.label,
        },
      });
    });

    const perTypeStyles = Array.from(typesPresent).map((type) => ({
      selector: `node[type = "${cssEscape(type)}"]`,
      style: {
        'background-color': fillForType(type),
        'border-color': strokeForType(type),
      },
    }));

    const useBreadthFirst = graph.nodes.length > 30;
    const layout = useBreadthFirst
      ? {
          name: 'breadthfirst',
          animate: false,
          padding: 100,
          spacingFactor: 3.2,
          directed: true,
          fit: true,
        }
      : {
          name: 'cose',
          animate: false,
          padding: 100,
          // Pushed hard to keep connected nodes visibly apart. Combined
          // with cy.fit() after layoutstop, the result fills the canvas
          // and labels are readable without zooming.
          idealEdgeLength: 320,
          nodeRepulsion: 150000,
          nodeOverlap: 80,
          gravity: 0.02,
          numIter: 3500,
          edgeElasticity: 80,
          nestingFactor: 1.4,
          fit: true,
        };

    const cy = window.cytoscape({
      container: element,
      elements,
      layout,
      style: [
        {
          selector: 'node',
          style: {
            'background-color': '#e8f0fe',
            'border-color': '#2f6fed',
            'border-width': 2.5,
            color: '#232429',
            content: 'data(label)',
            'font-size': 12,
            'font-weight': 500,
            'height': 56,
            'label': 'data(label)',
            'text-max-width': 160,
            'text-valign': 'bottom',
            'text-margin-y': 4,
            'text-wrap': 'ellipsis',
            'width': 56,
          },
        },
        ...perTypeStyles,
        {
          selector: 'node.missing',
          style: {
            'background-color': '#fff2f0',
            'border-color': '#d72222',
            'border-style': 'dashed',
          },
        },
        {
          selector: 'node:selected',
          style: {
            'border-color': '#1f4f9e',
            'border-width': 5,
          },
        },
        {
          // Root node gets a thicker stroke so it's distinguishable from
          // followable children. Combined with the legend, this orients
          // operators after a click-to-follow navigation.
          selector: 'node.is-root',
          style: {
            'border-width': 5,
            'font-weight': 700,
          },
        },
        {
          selector: 'edge',
          style: {
            'curve-style': 'bezier',
            'font-size': 10,
            'label': 'data(label)',
            'line-color': '#a4a8b1',
            'target-arrow-color': '#a4a8b1',
            'target-arrow-shape': 'triangle',
            'text-background-color': '#fff',
            'text-background-opacity': 1,
            'text-background-padding': 2,
            'width': 1.5,
          },
        },
      ],
      userZoomingEnabled: true,
      userPanningEnabled: true,
      wheelSensitivity: 0.25,
    });

    cy.on('tap', 'node', (event) => {
      const data = event.target.data();
      // Cmd/Ctrl + click follows immediately for power users.
      const native = event.originalEvent;
      if (data.followable && native && (native.metaKey || native.ctrlKey)) {
        followNode(data);
        return;
      }
      showEntityJson(element, data.id, data.label, data.missing, data);
    });

    cy.on('dbltap', 'node', (event) => {
      const data = event.target.data();
      if (data.followable) {
        followNode(data);
      }
    });

    renderLegend(element, typesPresent);
  }

  /**
   * Navigates to a node's own content-graph page so the operator can
   * explore its closure as a new root. Reachable via dbltap, cmd/ctrl-
   * click, or the "View graph from here" link in the side panel.
   */
  function followNode(data) {
    if (!data || !data.followable || !data.graphUrl) {
      return;
    }
    window.location.assign(data.graphUrl);
  }

  /**
   * Reads `--cg-color-<type>` from the closest container that defines it,
   * falling back to a hardcoded palette so the JS works even if the CSS
   * variables are absent (themes that strip module CSS, etc.).
   */
  function readTypeColor(type) {
    const root = document.querySelector('.content-graph-preview') || document.documentElement;
    const styles = window.getComputedStyle(root);
    const value = styles.getPropertyValue(`--cg-color-${type}`).trim();
    if (value) {
      return value;
    }
    const fallback = {
      node: '#2f6fed',
      user: '#7e3ad8',
      file: '#2a8a45',
      media: '#d4731a',
      taxonomy_term: '#0c8ea7',
      menu_link_content: '#b1308e',
      path_alias: '#5d5d5d',
      shortcut: '#8b6914',
      paragraph: '#b04018',
      block_content: '#2d6d6d',
      comment: '#6a4c93',
    };
    return fallback[type] || '#55565b';
  }

  function strokeForType(type) {
    return readTypeColor(type);
  }

  /**
   * Lightens the type color for the node fill. Keeping the fill close to
   * the stroke makes nodes scannable at a glance while preserving the
   * label contrast.
   */
  function fillForType(type) {
    const color = readTypeColor(type);
    return mixWithWhite(color, 0.82);
  }

  function mixWithWhite(hex, weight) {
    const m = hex.match(/^#?([0-9a-f]{6})$/i);
    if (!m) {
      return '#e8f0fe';
    }
    const value = parseInt(m[1], 16);
    const r = (value >> 16) & 0xff;
    const g = (value >> 8) & 0xff;
    const b = value & 0xff;
    const mr = Math.round(r + (255 - r) * weight);
    const mg = Math.round(g + (255 - g) * weight);
    const mb = Math.round(b + (255 - b) * weight);
    return `#${((mr << 16) | (mg << 8) | mb).toString(16).padStart(6, '0')}`;
  }

  function cssEscape(value) {
    return String(value).replace(/(["\\])/g, '\\$1');
  }

  function renderLegend(graphElement, typesPresent) {
    const existing = graphElement.parentNode.querySelector('.content-graph-preview__legend');
    if (existing) {
      existing.remove();
    }
    if (typesPresent.size === 0) {
      return;
    }
    const legend = document.createElement('div');
    legend.className = 'content-graph-preview__legend';
    legend.setAttribute('aria-label', Drupal.t('Legend: node color by entity type'));
    Array.from(typesPresent).sort().forEach((type) => {
      const item = document.createElement('span');
      item.className = 'content-graph-preview__legend-item';
      const swatch = document.createElement('span');
      swatch.className = 'content-graph-preview__legend-swatch';
      swatch.style.background = fillForType(type);
      swatch.style.borderColor = strokeForType(type);
      const label = document.createElement('span');
      label.textContent = type;
      item.appendChild(swatch);
      item.appendChild(label);
      legend.appendChild(item);
    });
    graphElement.parentNode.insertBefore(legend, graphElement);
  }

  function renderSvg(element, graph) {
    const width = Math.max(element.clientWidth || 900, 640);
    const height = Math.max(360, Math.min(760, 180 + graph.nodes.length * 70));
    const centerX = width / 2;
    const centerY = height / 2;
    const radius = Math.max(120, Math.min(width, height) / 2 - 80);
    const positions = {};

    element.innerHTML = '';
    const svg = createSvg('svg');
    svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
    svg.setAttribute('role', 'img');
    svg.setAttribute('class', 'content-graph-preview__svg');
    element.appendChild(svg);

    if (!graph.nodes.length) {
      const text = createSvg('text');
      text.setAttribute('x', centerX);
      text.setAttribute('y', centerY);
      text.setAttribute('text-anchor', 'middle');
      text.textContent = Drupal.t('No graph rows found. Rebuild or index content first.');
      svg.appendChild(text);
      return;
    }

    graph.nodes.forEach((node, index) => {
      const angle = graph.nodes.length === 1 ? 0 : (Math.PI * 2 * index) / graph.nodes.length - Math.PI / 2;
      positions[node.id] = {
        x: graph.nodes.length === 1 ? centerX : centerX + Math.cos(angle) * radius,
        y: graph.nodes.length === 1 ? centerY : centerY + Math.sin(angle) * radius,
      };
    });

    const edgeLayer = createSvg('g');
    edgeLayer.setAttribute('class', 'content-graph-preview__edges');
    svg.appendChild(edgeLayer);
    graph.edges.forEach((edge) => {
      const source = positions[edge.source];
      const target = positions[edge.target];
      if (!source || !target) {
        return;
      }
      const line = createSvg('line');
      line.setAttribute('x1', source.x);
      line.setAttribute('y1', source.y);
      line.setAttribute('x2', target.x);
      line.setAttribute('y2', target.y);
      edgeLayer.appendChild(line);

      const label = createSvg('text');
      label.setAttribute('x', (source.x + target.x) / 2);
      label.setAttribute('y', (source.y + target.y) / 2 - 6);
      label.setAttribute('text-anchor', 'middle');
      label.textContent = edge.label;
      edgeLayer.appendChild(label);
    });

    const nodeLayer = createSvg('g');
    nodeLayer.setAttribute('class', 'content-graph-preview__nodes');
    svg.appendChild(nodeLayer);
    const typesPresent = new Set();
    const rootId = graph.root && graph.root.id ? graph.root.id : null;
    graph.nodes.forEach((node) => {
      typesPresent.add(node.type);
      const position = positions[node.id];
      const group = createSvg('g');
      group.setAttribute('class', [node.missing ? 'is-missing' : '', node.id === rootId ? 'is-root' : ''].filter(Boolean).join(' '));
      group.setAttribute('tabindex', '0');
      group.setAttribute('role', 'button');
      group.style.cursor = 'pointer';
      const nodeData = {
        id: node.id,
        type: node.type,
        drupalId: node.drupalId || null,
        graphUrl: node.graphUrl || null,
        followable: !node.missing && !!node.graphUrl && node.id !== rootId,
      };
      group.addEventListener('click', (event) => {
        if (nodeData.followable && (event.metaKey || event.ctrlKey)) {
          followNode(nodeData);
          return;
        }
        showEntityJson(element, node.id, node.label, node.missing, nodeData);
      });
      group.addEventListener('dblclick', () => {
        if (nodeData.followable) {
          followNode(nodeData);
        }
      });
      group.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          showEntityJson(element, node.id, node.label, node.missing, nodeData);
        }
      });
      nodeLayer.appendChild(group);

      const circle = createSvg('circle');
      circle.setAttribute('cx', position.x);
      circle.setAttribute('cy', position.y);
      circle.setAttribute('r', 34);
      if (!node.missing) {
        circle.setAttribute('fill', fillForType(node.type));
        circle.setAttribute('stroke', strokeForType(node.type));
      }
      group.appendChild(circle);

      const type = createSvg('text');
      type.setAttribute('x', position.x);
      type.setAttribute('y', position.y - 42);
      type.setAttribute('text-anchor', 'middle');
      type.setAttribute('class', 'content-graph-preview__type');
      type.textContent = node.type;
      group.appendChild(type);

      const label = createSvg('text');
      label.setAttribute('x', position.x);
      label.setAttribute('y', position.y + 52);
      label.setAttribute('text-anchor', 'middle');
      label.textContent = truncate(node.label, 28);
      group.appendChild(label);
    });

    renderLegend(element, typesPresent);
  }

  function showEntityJson(graphElement, id, label, missing, nodeData) {
    const panel = ensurePanel();
    const [entityType, uuid] = id.split(':');
    panel.querySelector('.content-graph-preview__json-panel__title').textContent = label || id;
    panel.querySelector('.content-graph-preview__json-panel__subtitle').textContent = `${entityType} · ${uuid || '(unknown uuid)'}`;

    updateFollowLink(panel, nodeData);
    const body = panel.querySelector('.content-graph-preview__json-panel__body');

    if (!entityType || !uuid || missing) {
      body.textContent = JSON.stringify(
        { entity_type: entityType, uuid: uuid || null, missing: !!missing, note: 'Entity is missing from the graph or has no resolvable UUID.' },
        null,
        2,
      );
      return;
    }

    body.textContent = Drupal.t('Loading…');
    const basePath = (drupalSettings.path && drupalSettings.path.baseUrl) || '/';
    const url = `${basePath}admin/content/content-graph/entity/${encodeURIComponent(entityType)}/${encodeURIComponent(uuid)}/json`;
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
      })
      .then((data) => {
        body.textContent = JSON.stringify(data, null, 2);
      })
      .catch((error) => {
        body.textContent = JSON.stringify({ error: error.message }, null, 2);
      });
  }

  /**
   * Shows or hides the panel's "View graph from here" link depending on
   * whether the selected node can be drilled into. The same affordance
   * works for users who can't easily double-click (touch, accessibility
   * tools, screen readers).
   */
  function updateFollowLink(panel, nodeData) {
    const link = panel.querySelector('.content-graph-preview__json-panel__follow');
    if (!link) {
      return;
    }
    if (nodeData && nodeData.followable && nodeData.graphUrl) {
      link.href = nodeData.graphUrl;
      link.hidden = false;
    }
    else {
      link.removeAttribute('href');
      link.hidden = true;
    }
  }

  function ensurePanel() {
    let panel = document.querySelector('.content-graph-preview__json-panel');
    if (panel) {
      return panel;
    }
    panel = document.createElement('aside');
    panel.className = 'content-graph-preview__json-panel';
    panel.setAttribute('aria-label', Drupal.t('Selected entity JSON'));
    panel.setAttribute('role', 'complementary');
    panel.setAttribute('tabindex', '-1');

    const header = document.createElement('header');
    header.className = 'content-graph-preview__json-panel__header';
    const title = document.createElement('h3');
    title.className = 'content-graph-preview__json-panel__title';
    title.textContent = Drupal.t('Select a node');
    const subtitle = document.createElement('p');
    subtitle.className = 'content-graph-preview__json-panel__subtitle';
    subtitle.textContent = '';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'content-graph-preview__json-panel__close';
    close.setAttribute('aria-label', Drupal.t('Close JSON panel'));
    close.textContent = '×';
    const removePanel = () => {
      document.removeEventListener('keydown', onKeydown);
      panel.remove();
    };
    const onKeydown = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        removePanel();
      }
    };
    close.addEventListener('click', removePanel);
    document.addEventListener('keydown', onKeydown);

    const follow = document.createElement('a');
    follow.className = 'content-graph-preview__json-panel__follow';
    follow.textContent = Drupal.t('View graph from here →');
    follow.hidden = true;
    follow.setAttribute('aria-label', Drupal.t('Open this entity\'s content graph'));

    header.appendChild(title);
    header.appendChild(subtitle);
    header.appendChild(follow);
    header.appendChild(close);

    const body = document.createElement('pre');
    body.className = 'content-graph-preview__json-panel__body';
    body.textContent = Drupal.t('Click a node in the graph to inspect its JSON.');

    panel.appendChild(header);
    panel.appendChild(body);
    document.body.appendChild(panel);
    return panel;
  }

  function createSvg(name) {
    return document.createElementNS('http://www.w3.org/2000/svg', name);
  }

  function truncate(value, length) {
    return value.length > length ? `${value.substring(0, length - 1)}…` : value;
  }
})(Drupal, drupalSettings, once);
