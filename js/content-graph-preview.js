(function (Drupal, drupalSettings, once) {
  Drupal.behaviors.contentGraphPreview = {
    attach(context) {
      const previews = drupalSettings.contentGraphPreview || {};
      Object.keys(previews).forEach((id) => {
        once('content-graph-preview', `#${id}`, context).forEach((element) => {
          renderGraph(element, previews[id]);
        });
      });
    },
  };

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
    graph.nodes.forEach((node) => {
      elements.push({
        data: {
          id: node.id,
          label: node.label,
          type: node.type,
          missing: node.missing,
        },
        classes: node.missing ? 'missing' : '',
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

    const cy = window.cytoscape({
      container: element,
      elements,
      layout: {
        name: graph.nodes.length > 20 ? 'breadthfirst' : 'cose',
        animate: false,
        padding: 40,
      },
      style: [
        {
          selector: 'node',
          style: {
            'background-color': '#e8f0fe',
            'border-color': '#2f6fed',
            'border-width': 2,
            color: '#232429',
            content: 'data(label)',
            'font-size': 11,
            'height': 46,
            'label': 'data(label)',
            'text-max-width': 120,
            'text-valign': 'bottom',
            'text-wrap': 'ellipsis',
            'width': 46,
          },
        },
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
            'border-width': 4,
          },
        },
        {
          selector: 'edge',
          style: {
            'curve-style': 'bezier',
            'font-size': 10,
            'label': 'data(label)',
            'line-color': '#8e929c',
            'target-arrow-color': '#8e929c',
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
    });

    cy.on('tap', 'node', (event) => {
      const data = event.target.data();
      showEntityJson(element, data.id, data.label, data.missing);
    });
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
    graph.nodes.forEach((node) => {
      const position = positions[node.id];
      const group = createSvg('g');
      group.setAttribute('class', node.missing ? 'is-missing' : '');
      group.setAttribute('tabindex', '0');
      group.setAttribute('role', 'button');
      group.style.cursor = 'pointer';
      group.addEventListener('click', () => showEntityJson(element, node.id, node.label, node.missing));
      group.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          showEntityJson(element, node.id, node.label, node.missing);
        }
      });
      nodeLayer.appendChild(group);

      const circle = createSvg('circle');
      circle.setAttribute('cx', position.x);
      circle.setAttribute('cy', position.y);
      circle.setAttribute('r', 34);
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
  }

  function showEntityJson(graphElement, id, label, missing) {
    const panel = ensurePanel();
    const [entityType, uuid] = id.split(':');
    panel.querySelector('.content-graph-preview__json-panel__title').textContent = label || id;
    panel.querySelector('.content-graph-preview__json-panel__subtitle').textContent = `${entityType} · ${uuid || '(unknown uuid)'}`;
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
    header.appendChild(title);
    header.appendChild(subtitle);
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
