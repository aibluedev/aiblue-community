### Illustrative review route

Nodes:
- prepare: Prepare source
- checks: Checks pass\?
- repair: Repair and recheck
- qualify: Qualify artifact
- release: Release accepted

Edges:
- prepare → checks
- checks → repair — No
- checks → qualify — Yes
- qualify → release
