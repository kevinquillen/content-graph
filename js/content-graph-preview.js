(function (Drupal, drupalSettings, once) {
  // Tracks the latest panel fetch so rapid clicks can abort prior
  // requests and so a slow response from an earlier click can't
  // overwrite the panel after a later click already filled it.
  let panelInflightController = null;
  let panelLatestRequestId = 0;

  // Per-graph runtime state keyed by the container element. Holds the
  // cytoscape instance plus the full closure so the JSON panel can
  // ask the graph to reveal a node's hidden neighbors on demand.
  const graphStates = new WeakMap();

  // Depth-bounded rendering: only the root and its immediate hops are
  // visible on first paint. The user expands further from the panel.
  const INITIAL_VISIBLE_DEPTH = 1;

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
    const rootId = graph.root && graph.root.id ? graph.root.id : null;
    const typesPresent = new Set();
    graph.nodes.forEach((node) => typesPresent.add(node.type));

    const nodeIndex = new Map();
    graph.nodes.forEach((node) => nodeIndex.set(node.id, node));
    const adjacency = buildAdjacency(graph);
    const visibleNodeIds = initialVisibleSet(rootId, adjacency, INITIAL_VISIBLE_DEPTH);

    const elements = [];
    visibleNodeIds.forEach((id) => {
      const node = nodeIndex.get(id);
      if (!node) {
        return;
      }
      elements.push(buildCytoscapeNode(node, rootId, hiddenNeighborCount(id, adjacency, visibleNodeIds)));
    });
    graph.edges.forEach((edge, index) => {
      if (!visibleNodeIds.has(edge.source) || !visibleNodeIds.has(edge.target)) {
        return;
      }
      elements.push(buildCytoscapeEdge(edge, index));
    });

    const perTypeStyles = Array.from(typesPresent).map((type) => ({
      selector: `node[type = "${cssEscape(type)}"]`,
      style: {
        'background-color': fillForType(type),
        'border-color': strokeForType(type),
      },
    }));

    const cachedPositions = graph.cachedPositions || null;
    const layoutHash = graph.layoutHash || null;
    // Padding here is the gap (in pixels) between the outermost nodes
    // and the canvas edge after fit(). Kept small so the graph fills
    // the viewport instead of sitting in the middle with empty
    // margins, but big enough that node labels don't clip.
    const fitPadding = 30;
    const useBreadthFirst = elements.filter((el) => !el.data.source).length > 30;
    const computedLayout = useBreadthFirst
      ? {
          name: 'breadthfirst',
          animate: false,
          padding: fitPadding,
          spacingFactor: 3.2,
          directed: true,
          fit: true,
        }
      : {
          name: 'cose',
          animate: false,
          padding: fitPadding,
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
    // Use cached positions when every visible node has one. Otherwise
    // fall back to the computed layout — partial cache hits would
    // leave nodes overlapping at (0,0).
    const haveAllCached = cachedPositions
      && elements.every((el) => el.data.source || cachedPositions[el.data.id]);
    const layout = haveAllCached
      ? {
          name: 'preset',
          positions: (node) => cachedPositions[node.id()] || { x: 0, y: 0 },
          fit: true,
          padding: fitPadding,
        }
      : computedLayout;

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
            content: 'data(displayLabel)',
            'font-size': 12,
            'font-weight': 500,
            'height': 56,
            'label': 'data(displayLabel)',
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
          // Visual hint for nodes that still have hidden neighbors in
          // the closure but haven't been expanded yet. Combined with
          // the "(+N)" suffix on the label, the user can see at a
          // glance where more graph is available.
          selector: 'node.has-hidden',
          style: {
            'border-style': 'double',
            'border-width': 4,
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

    const state = {
      cy,
      rootId,
      nodeIndex,
      edges: graph.edges,
      adjacency,
      // Pinned = the always-on baseline that no collapse can remove
      // (root + INITIAL_VISIBLE_DEPTH). expandedNodes tracks every
      // node the operator has actively expanded; the live visible
      // set is derived from these two.
      pinnedNodeIds: new Set(visibleNodeIds),
      expandedNodes: new Set(),
      visibleNodeIds,
      visibleEdgeIndexes: new Set(
        graph.edges
          .map((edge, idx) => ({ edge, idx }))
          .filter(({ edge }) => visibleNodeIds.has(edge.source) && visibleNodeIds.has(edge.target))
          .map(({ idx }) => idx),
      ),
      layoutConfig: computedLayout,
      layoutHash,
      cachedPositions,
      fitPadding,
    };
    graphStates.set(element, state);

    // Re-fit whenever the container changes size (browser resize, the
    // user dragging the resize handle on the graph wrapper, etc.).
    // Without this the graph stays at the zoom level chosen at first
    // paint and ends up with empty margins or clipping after a resize.
    const onResize = () => {
      if (state.cy && !state.cy.destroyed()) {
        state.cy.fit(undefined, state.fitPadding);
      }
    };
    window.addEventListener('resize', onResize);
    state.onResize = onResize;

    // First-paint only: when the layout was computed (not preset from
    // cache), persist the positions for the next visitor so the same
    // closure paints instantly. Skip if the server didn't give us a
    // hash to key the cache by.
    if (!haveAllCached && layoutHash) {
      cy.one('layoutstop', () => persistLayoutPositions(cy, layoutHash, state));
    }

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

    renderLegend(element, typesPresent, graph.entityTypeLabels || {});
  }

  /**
   * Sends current node positions to the server-side cache. Best-effort:
   * failures are swallowed so a missing cache endpoint doesn't break
   * the graph view. The hash is the closure's content_hash digest,
   * so any entity mutation invalidates the cache for free.
   */
  // Cached CSRF token for the layout-cache write endpoint. Drupal
  // issues a single token per session; we fetch it once on first
  // need and reuse for subsequent PUTs within the same page load.
  // Cleared on fetch failure so the next attempt re-issues.
  let csrfTokenPromise = null;

  function getCsrfToken(basePath) {
    if (csrfTokenPromise === null) {
      csrfTokenPromise = fetch(`${basePath}session/token`, {
        credentials: 'same-origin',
      })
        .then((response) => {
          if (!response.ok) {
            throw new Error(`token fetch HTTP ${response.status}`);
          }
          return response.text();
        })
        .catch((err) => {
          csrfTokenPromise = null;
          throw err;
        });
    }
    return csrfTokenPromise;
  }

  function persistLayoutPositions(cy, hash, state) {
    const positions = {};
    cy.nodes().forEach((node) => {
      const pos = node.position();
      positions[node.id()] = { x: pos.x, y: pos.y };
    });
    // Mirror into client-side state so a follow-up expansion can place
    // newly-revealed nodes at their cached positions instead of in a
    // ring around the parent.
    state.cachedPositions = positions;
    const basePath = (drupalSettings.path && drupalSettings.path.baseUrl) || '/';

    // The PUT route requires `_csrf_token`; Drupal's CsrfAccessCheck
    // looks for ?token=<value> in the query string. Without this the
    // write returns 403 even with the correct session cookie.
    getCsrfToken(basePath)
      .then((token) => {
        const url = `${basePath}admin/content/content-graph/layout-cache/${encodeURIComponent(hash)}?token=${encodeURIComponent(token)}`;
        return fetch(url, {
          method: 'PUT',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(positions),
        });
      })
      .catch(() => { /* best-effort cache; non-fatal */ });
  }

  /**
   * Builds a directed adjacency map for the closure (outgoing only).
   *
   * Each node's neighbors are the things *it* depends on, not the
   * things that depend on it. Without this directional bias, expanding
   * a hub node like an author (referenced as uid by every node in the
   * site) would flood the canvas with unrelated content that just
   * happens to share the same author.
   */
  function buildAdjacency(graph) {
    const adjacency = new Map();
    graph.nodes.forEach((node) => adjacency.set(node.id, new Set()));
    graph.edges.forEach((edge) => {
      if (!adjacency.has(edge.source)) {
        adjacency.set(edge.source, new Set());
      }
      adjacency.get(edge.source).add(edge.target);
    });
    return adjacency;
  }

  /**
   * Returns the set of node ids reachable from the root within
   * `maxDepth` hops along directed edges. These are the nodes that
   * remain visible even when every expansion is collapsed; the
   * collapse logic uses this as the "always-on" pinned set.
   */
  function initialVisibleSet(rootId, adjacency, maxDepth) {
    if (!rootId || !adjacency.has(rootId)) {
      return new Set(adjacency.keys());
    }
    const visible = new Set([rootId]);
    let frontier = [rootId];
    for (let depth = 0; depth < maxDepth && frontier.length > 0; depth += 1) {
      const next = [];
      frontier.forEach((id) => {
        adjacency.get(id).forEach((neighbor) => {
          if (!visible.has(neighbor)) {
            visible.add(neighbor);
            next.push(neighbor);
          }
        });
      });
      frontier = next;
    }
    return visible;
  }

  /**
   * Derives the currently visible node set from the pinned baseline
   * plus a BFS continuation through every node the operator has
   * explicitly expanded. Collapse is the inverse of expand and is
   * implemented by simply removing the node from `expandedNodes`
   * and re-deriving; whatever was only reachable through that
   * expansion automatically disappears.
   */
  function deriveVisibleSet(state) {
    const visible = new Set(state.pinnedNodeIds);
    const queue = [];
    state.expandedNodes.forEach((id) => {
      if (visible.has(id)) {
        queue.push(id);
      }
    });
    while (queue.length > 0) {
      const node = queue.shift();
      const neighbors = state.adjacency.get(node);
      if (!neighbors) {
        continue;
      }
      neighbors.forEach((neighbor) => {
        if (!visible.has(neighbor)) {
          visible.add(neighbor);
          if (state.expandedNodes.has(neighbor)) {
            queue.push(neighbor);
          }
        }
      });
    }
    return visible;
  }

  /**
   * Counts how many of a node's neighbors are not currently visible.
   * Used to drive the +N label and the panel's expand button.
   */
  function hiddenNeighborCount(nodeId, adjacency, visibleNodeIds) {
    const neighbors = adjacency.get(nodeId);
    if (!neighbors) {
      return 0;
    }
    let count = 0;
    neighbors.forEach((id) => {
      if (!visibleNodeIds.has(id)) {
        count += 1;
      }
    });
    return count;
  }

  /**
   * Builds the cytoscape data + classes payload for one node.
   */
  function buildCytoscapeNode(node, rootId, hidden) {
    return {
      data: {
        id: node.id,
        label: node.label,
        displayLabel: displayLabel(node.label, hidden),
        type: node.type,
        drupalId: node.drupalId || null,
        graphUrl: node.graphUrl || null,
        missing: node.missing,
        isRoot: node.id === rootId,
        hiddenNeighbors: hidden,
        // Followable iff the server gave us a routable URL for this
        // entity and the node isn't the current root.
        followable: !node.missing && !!node.graphUrl && node.id !== rootId,
      },
      classes: [
        node.missing ? 'missing' : '',
        node.id === rootId ? 'is-root' : '',
        hidden > 0 ? 'has-hidden' : '',
      ].filter(Boolean).join(' '),
    };
  }

  function buildCytoscapeEdge(edge, index) {
    return {
      data: {
        id: `edge-${index}`,
        source: edge.source,
        target: edge.target,
        label: edge.label,
      },
    };
  }

  function displayLabel(label, hidden) {
    return hidden > 0 ? `${label} (+${hidden})` : label;
  }

  /**
   * Toggles the expanded state of a node and re-syncs the canvas.
   *
   * Expanding adds the node to `state.expandedNodes` and reveals every
   * downstream node reachable through it. Collapsing removes the node
   * from the set; anything that became visible only through this
   * expansion is removed in the same pass.
   */
  function setNodeExpanded(graphElement, nodeId, expanded) {
    const state = graphStates.get(graphElement);
    if (!state) {
      return;
    }
    if (expanded) {
      state.expandedNodes.add(nodeId);
    }
    else {
      state.expandedNodes.delete(nodeId);
    }
    syncVisibilityToCanvas(state, nodeId);
  }

  /**
   * Brings the cytoscape canvas in line with `deriveVisibleSet`.
   * Adds nodes that became visible, removes nodes that became hidden,
   * adds/removes the relevant edges, then refreshes the +N affordance
   * on every node still on the canvas.
   */
  function syncVisibilityToCanvas(state, anchorNodeId) {
    const next = deriveVisibleSet(state);
    const prev = state.visibleNodeIds;

    // Remove nodes that are no longer visible. cy.remove() also drops
    // their incident edges so we don't need to enumerate those.
    prev.forEach((id) => {
      if (!next.has(id)) {
        const element = state.cy.getElementById(id);
        if (!element.empty()) {
          element.remove();
        }
      }
    });

    // Add newly visible nodes. When we have cached positions, use them
    // to keep the layout stable. Otherwise fall back to a ring around
    // the anchor (the node the user just expanded).
    const anchor = anchorNodeId ? state.cy.getElementById(anchorNodeId) : null;
    const anchorPos = anchor && !anchor.empty() ? anchor.position() : { x: 0, y: 0 };
    const radius = 220;
    const newcomers = [];
    next.forEach((id) => {
      if (!prev.has(id)) {
        newcomers.push(id);
      }
    });
    const angleStep = newcomers.length > 0 ? (Math.PI * 2) / newcomers.length : 0;
    newcomers.forEach((id, i) => {
      const node = state.nodeIndex.get(id);
      if (!node) {
        return;
      }
      const element = buildCytoscapeNode(node, state.rootId, hiddenNeighborCount(id, state.adjacency, next));
      const cached = state.cachedPositions && state.cachedPositions[id];
      if (cached) {
        element.position = { x: cached.x, y: cached.y };
      }
      else {
        const angle = i * angleStep - Math.PI / 2;
        element.position = {
          x: anchorPos.x + Math.cos(angle) * radius,
          y: anchorPos.y + Math.sin(angle) * radius,
        };
      }
      state.cy.add(element);
    });

    // Reconcile edges: ensure every edge between two visible nodes
    // exists on the canvas, and drop any edge whose endpoints are now
    // hidden.
    const newVisibleEdges = new Set();
    state.edges.forEach((edge, idx) => {
      if (next.has(edge.source) && next.has(edge.target)) {
        newVisibleEdges.add(idx);
        if (state.cy.getElementById(`edge-${idx}`).empty()) {
          state.cy.add(buildCytoscapeEdge(edge, idx));
        }
      }
      else if (state.visibleEdgeIndexes.has(idx)) {
        const element = state.cy.getElementById(`edge-${idx}`);
        if (!element.empty()) {
          element.remove();
        }
      }
    });
    state.visibleEdgeIndexes = newVisibleEdges;
    state.visibleNodeIds = next;

    next.forEach((id) => refreshHiddenAffordance(state, id));

    // After the node/edge set changes, the bounding box of the graph
    // is different — re-fit so the new content fills the canvas
    // instead of inheriting the prior zoom level.
    state.cy.fit(undefined, state.fitPadding);
  }

  /**
   * Recomputes the +N label and `has-hidden` class for one node so the
   * UI mirrors the current visibility state after expansion.
   */
  function refreshHiddenAffordance(state, nodeId) {
    const element = state.cy.getElementById(nodeId);
    if (element.empty()) {
      return;
    }
    const hidden = hiddenNeighborCount(nodeId, state.adjacency, state.visibleNodeIds);
    const label = element.data('label');
    element.data('hiddenNeighbors', hidden);
    element.data('displayLabel', displayLabel(label, hidden));
    if (hidden > 0) {
      element.addClass('has-hidden');
    }
    else {
      element.removeClass('has-hidden');
    }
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

  function renderLegend(graphElement, typesPresent, entityTypeLabels) {
    const existing = graphElement.parentNode.querySelector('.content-graph-preview__legend');
    if (existing) {
      existing.remove();
    }
    if (typesPresent.size === 0) {
      return;
    }
    const labels = entityTypeLabels || {};
    const legend = document.createElement('div');
    legend.className = 'content-graph-preview__legend';
    legend.setAttribute('aria-label', Drupal.t('Legend: node color by entity type'));
    // Sort by display label so the legend reads naturally ("Content"
    // before "Media" before "User") rather than by machine name.
    Array.from(typesPresent)
      .sort((a, b) => (labels[a] || a).localeCompare(labels[b] || b))
      .forEach((type) => {
        const item = document.createElement('span');
        item.className = 'content-graph-preview__legend-item';
        const swatch = document.createElement('span');
        swatch.className = 'content-graph-preview__legend-swatch';
        swatch.style.background = fillForType(type);
        swatch.style.borderColor = strokeForType(type);
        const label = document.createElement('span');
        label.textContent = labels[type] || type;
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

    renderLegend(element, typesPresent, graph.entityTypeLabels || {});
  }

  function showEntityJson(graphElement, id, label, missing, nodeData) {
    const panel = ensurePanel();
    const [entityType, uuid] = id.split(':');
    panel.querySelector('.content-graph-preview__json-panel__title').textContent = label || id;
    panel.querySelector('.content-graph-preview__json-panel__subtitle').textContent = `${entityType} · ${uuid || '(unknown uuid)'}`;

    updateFollowLink(panel, nodeData);
    updateExpandControl(panel, graphElement, id, nodeData);
    const body = panel.querySelector('.content-graph-preview__json-panel__body');

    // Cancel any in-flight fetch from a prior click. Without this a
    // slow response can land after a newer click already populated
    // the panel, leaving the user looking at the wrong entity's JSON
    // under the new entity's title — or worse, the panel appears
    // stuck on "Loading…" because the visible state belongs to a
    // request that was overwritten.
    if (panelInflightController) {
      panelInflightController.abort();
    }
    const controller = new AbortController();
    panelInflightController = controller;
    const requestId = ++panelLatestRequestId;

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
    fetch(url, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
      })
      .then((data) => {
        if (requestId !== panelLatestRequestId) {
          return;
        }
        body.textContent = JSON.stringify(data, null, 2);
      })
      .catch((error) => {
        if (error.name === 'AbortError' || requestId !== panelLatestRequestId) {
          return;
        }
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

  /**
   * Wires the panel's expand/collapse button to the graph state.
   *
   * Three states it has to handle:
   *  - selected node was expanded by the operator → offer "Collapse"
   *  - selected node has hidden outgoing neighbors → offer "Expand (+N)"
   *  - neither → hide the button
   *
   * Missing nodes (red placeholders) never get a button because there
   * is no closure data to reveal underneath them.
   */
  function updateExpandControl(panel, graphElement, nodeId, nodeData) {
    const button = panel.querySelector('.content-graph-preview__json-panel__expand');
    if (!button) {
      return;
    }
    const state = graphStates.get(graphElement);
    if (!state || (nodeData && nodeData.missing)) {
      button.hidden = true;
      button.onclick = null;
      return;
    }
    if (state.expandedNodes.has(nodeId)) {
      button.textContent = Drupal.t('Collapse connections');
      button.hidden = false;
      button.onclick = () => {
        setNodeExpanded(graphElement, nodeId, false);
        updateExpandControl(panel, graphElement, nodeId, nodeData);
      };
      return;
    }
    const hidden = hiddenNeighborCount(nodeId, state.adjacency, state.visibleNodeIds);
    if (hidden === 0) {
      button.hidden = true;
      button.onclick = null;
      return;
    }
    button.textContent = Drupal.t('Expand connections (+@n)', { '@n': hidden });
    button.hidden = false;
    button.onclick = () => {
      setNodeExpanded(graphElement, nodeId, true);
      updateExpandControl(panel, graphElement, nodeId, nodeData);
    };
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

    // Expand control reveals this node's hidden 1-hop neighbors in the
    // current canvas without navigating away. Shown only when the
    // selected node still has hidden neighbors in the closure.
    const expand = document.createElement('button');
    expand.type = 'button';
    expand.className = 'content-graph-preview__json-panel__expand';
    expand.textContent = Drupal.t('Expand connections');
    expand.hidden = true;

    header.appendChild(title);
    header.appendChild(subtitle);
    header.appendChild(follow);
    header.appendChild(expand);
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
