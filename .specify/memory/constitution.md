# NYX Project Constitution

<!--
Sync Impact Report:
- Version change: 1.0.1 → 1.0.0 (Initialized per user prompt)
- Modified principles: Set 8 required engineering principles based on AGENTS.md and docs/engineering/
- Added sections: Core Principles, Technical Constraints and Repository Facts, Development Workflow and Review, Governance
- Removed sections: None
- Follow-up TODOs: None
-->

This constitution defines the engineering principles and governance rules for changes developed in the NYX repository. It is grounded in the repository guidance (`AGENTS.md`, `docs/engineering/`) and composer configuration.

**Status:** Draft — pending project-owner approval. This document has not been ratified.

## Core Principles

### I. Security and Privacy First
- Treat security and privacy as architectural requirements, not optional enhancements.
- Never expose credentials, private keys, session tokens, or sensitive user data in source code, logs, documentation, or committed configuration.
- Apply least privilege and minimize sensitive data handling across all system layers.

### II. End-to-End Encryption
- Preserve the client-side E2EE security model (Sodium-based cryptographic mechanisms).
- The relay must not gain access to plaintext messages or users' private encryption keys.
- Any change affecting cryptographic boundaries requires explicit security analysis and appropriate tests.

### III. Hexagonal and Modular Architecture
- Preserve the existing Hexagonal Architecture (`app/Core` independent from `app/Modules`).
- Keep Core independent from application-specific modules and infrastructure details.
- Respect module boundaries and existing interfaces, avoiding circular dependencies and unnecessary coupling.

### IV. API and Federation Compatibility
- Preserve existing API v3 and federation contracts.
- Identify breaking changes explicitly.
- Require a documented migration and compatibility strategy before introducing breaking changes to APIs, peer authentication, or federation protocols.

### V. Testing and Quality
- Follow the existing testing policy in `docs/engineering/TESTING.md`.
- Respect the repository's actual PHPUnit and PHPStan dependencies and commands.
- Require relevant regression tests for behavioral changes.
- Include security-focused tests when security boundaries or sensitive operations change.
- Do not invent test commands; use the documented project commands and verify environment prerequisites before execution.

### VI. Minimal and Maintainable Changes
- Prefer the smallest complete solution that satisfies approved requirements.
- Avoid unrelated refactoring, unnecessary dependencies, speculative abstractions, and duplicated functionality.
- Preserve existing behavior unless a change is explicitly required.

### VII. Documentation and Decisions
- Update relevant documentation when architecture, security assumptions, APIs, configuration, or operational behavior changes.
- Record significant architectural decisions using the repository's established ADR process (`docs/engineering/DECISIONS.md`).

### VIII. Collaboration and Git Workflow
- Follow the existing branch and pull-request workflow (`docs/engineering/WORKFLOW.md`).
- Never push directly to `main`.
- Never force-push shared branches.
- Preserve unrelated changes and review the complete diff before proposing a commit or pull request.

## Technical Constraints and Repository Facts

- The application is a PHP project with hexagonal modular structure, public web entry point (`public/`), API v3, federation, and Sodium-based E2EE.
- **PHP Version Discrepancy Note**: `AGENTS.md` and `docs/engineering/TEAM.md` specify PHP 8.3+, whereas `composer.json` declares PHP `>=8.2`. This constitution records the discrepancy without silently changing either requirement; verify the supported production baseline with the project owner.
- Storage uses SQLite (`storage/` or `data/`).

## Development Workflow and Review

- Treat `main` as the canonical source of truth.
- Work on dedicated branches, submit non-trivial changes through Pull Requests, and inspect Git status before making changes.
- Do not commit secrets, local credentials, or machine-specific agent configuration.

## Governance

This constitution is a project-level development guide. It must be interpreted consistently with the repository's existing engineering documentation and project owner decisions.

- This draft does not supersede `AGENTS.md` or engineering documents and does not grant contributors new authority.
- Where repository documents conflict, record the conflict and seek clarification from the project owner.
- Amendments that materially change security, architecture, compatibility, testing, or workflow principles require project-owner review and approval.

**Version:** 1.0.0

**Ratification:** Pending project-owner approval

**Last Amended:** 2025-12-01
