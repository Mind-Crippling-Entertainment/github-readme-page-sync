(function (blocks, element, blockEditor, components) {
  const el = element.createElement;
  const InspectorControls = blockEditor.InspectorControls;
  const PanelBody = components.PanelBody;
  const TextControl = components.TextControl;
  const ToggleControl = components.ToggleControl;

  blocks.registerBlockType("github-readme-page-sync/project", {
    title: "GitHub Project (README & Changes)",
    icon: "media-code",
    category: "embed",
    description: "Embed any GitHub repository README, latest release assets, and recent commit changes in any theme.",
    attributes: {
      repo: { type: "string", default: "" },
      branch: { type: "string", default: "" },
      show_meta: { type: "boolean", default: true },
      show_releases: { type: "boolean", default: true },
      show_commits: { type: "boolean", default: true },
      show_readme: { type: "boolean", default: true },
    },
    edit: function (props) {
      const attrs = props.attributes;
      return el(
        element.Fragment,
        null,
        el(
          InspectorControls,
          null,
          el(
            PanelBody,
            { title: "GitHub Repository Settings", initialOpen: true },
            el(TextControl, {
              label: "GitHub URL or owner/repo",
              help: "Leave blank to use the repository linked to this page.",
              value: attrs.repo,
              onChange: (val) => props.setAttributes({ repo: val }),
            }),
            el(TextControl, {
              label: "Branch (optional)",
              value: attrs.branch,
              onChange: (val) => props.setAttributes({ branch: val }),
            }),
            el(ToggleControl, {
              label: "Show Meta Bar",
              checked: attrs.show_meta,
              onChange: (val) => props.setAttributes({ show_meta: val }),
            }),
            el(ToggleControl, {
              label: "Show Latest Release",
              checked: attrs.show_releases,
              onChange: (val) => props.setAttributes({ show_releases: val }),
            }),
            el(ToggleControl, {
              label: "Show README.md",
              checked: attrs.show_readme,
              onChange: (val) => props.setAttributes({ show_readme: val }),
            }),
            el(ToggleControl, {
              label: "Show Recent Commits",
              checked: attrs.show_commits,
              onChange: (val) => props.setAttributes({ show_commits: val }),
            })
          )
        ),
        el(
          "div",
          {
            style: {
              padding: "16px",
              border: "1px dashed currentColor",
              borderRadius: "8px",
            },
          },
          el("strong", null, "GitHub Project Sync Block"),
          el(
            "p",
            { style: { margin: "6px 0 0", opacity: 0.8 } },
            attrs.repo
              ? "Repository: " + attrs.repo + (attrs.branch ? " (" + attrs.branch + ")" : "")
              : "Uses the GitHub repository linked to this page (or set owner/repo in the right sidebar)."
          )
        )
      );
    },
    save: function () {
      return null; // Dynamic server-side render
    },
  });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components);
