# Synthetic wire example

This example has no live model, deployment or performance result. It illustrates the same content in both editions.

```aiblue-rich
{"schema":"aiblue.rich/1","type":"columns","panels":[{"title":"Prepare","body":"Pin the final source and complete its checks."},{"title":"Qualify","body":"Verify behavior on the exact signed artifact."}]}
```

```aiblue-rich
{"schema":"aiblue.rich/1","type":"callout","title":"Illustrative plan","tone":"info","icon":"info","body":"This example is **synthetic**. No installation has changed."}
```

```aiblue-rich
{"schema":"aiblue.rich/1","type":"chart","title":"Illustrative workload","kind":"bar","labels":["Text","Table","Diagram"],"series":[{"label":"Fixture count","values":[8,5,3]}],"x_label":"Content class","y_label":"Count","unit":"fixtures","caption":"Synthetic example; not a latency benchmark."}
```

```aiblue-rich
{"schema":"aiblue.rich/1","type":"diagram","title":"Illustrative review route","direction":"TD","nodes":[{"id":"prepare","label":"Prepare source","kind":"start"},{"id":"checks","label":"Checks pass?","kind":"decision"},{"id":"repair","label":"Repair and recheck","kind":"end"},{"id":"qualify","label":"Qualify artifact","kind":"process"},{"id":"release","label":"Release accepted","kind":"end"}],"edges":[{"from":"prepare","to":"checks"},{"from":"checks","to":"repair","label":"No"},{"from":"checks","to":"qualify","label":"Yes"},{"from":"qualify","to":"release"}]}
```

```aiblue-rich
{"schema":"aiblue.rich/1","type":"sequence","title":"Illustrative message display","participants":[{"id":"runtime","label":"Runtime"},{"id":"view","label":"Authorized view"},{"id":"chat","label":"Chat"}],"messages":[{"from":"runtime","to":"view","label":"Committed text","kind":"message"},{"from":"view","to":"chat","label":"Authorized snapshot","kind":"message"},{"from":"chat","to":"view","label":"Next authorized poll","kind":"reply"}]}
```

```aiblue-rich
{"schema":"aiblue.rich/1","type":"timeline","title":"Illustrative implementation steps","items":[{"label":"Contract","body":"Freeze the schema and examples.","status":"complete"},{"label":"Native components","body":"Implement and review the shared renderer.","status":"current"},{"label":"Release qualification","body":"Run the exact-source acceptance.","status":"pending"}]}
```

```aiblue-rich
{"schema":"aiblue.rich/1","type":"math","title":"Mean of observed samples","expression":"\\bar{x}=\\frac{1}{n}\\sum_{i=1}^{n}x_i","display":true}
```
