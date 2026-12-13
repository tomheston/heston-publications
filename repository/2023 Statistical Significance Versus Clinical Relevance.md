<!-- provenance: DOI=10.7759/cureus.47741; sources=UW repository metadata -->
# Statistical Significance Versus Clinical Relevance: A Head-to-Head Comparison of the Fragility Index and Relative Risk Index

**Author:** Thomas F. Heston  
**Published in:** *Cureus* 2023  
**Type:** Journal article  
**DOI:** https://doi.org/10.7759/cureus.47741  
**PDF:** [2023 Statistical Significance Versus Clinical Relevance.pdf](2023%20Statistical%20Significance%20Versus%20Clinical%20Relevance.pdf)  
**UW Repository:** https://faculty.washington.edu/theston/repository/2023%20Statistical%20Significance%20Versus%20Clinical%20Relevance.pdf

## Abstract
Background In biostatistics, assessing the fragility of research findings is crucial for understanding their clinical significance. This study focuses on the fragility index, unit fragility index, and relative risk index as measures to evaluate statistical fragility. The fragility indices assess the susceptibility of p-values to change significance with minor alterations in outcomes within a 2x2 contingency table. In contrast, the relative risk index quantifies the deviation of observed findings from therapeutic equivalence, the point at which the relative risk equals 1. While the fragility indices have intuitive appeal and have been widely applied, their behavior across a wide range of contingency tables has not been rigorously evaluated. Methods Using a Python software program, a simulation approach was employed to generate random 2x2 contingency tables. All tables under consideration exhibited p-values < 0.05 according to Fisher's exact test. Subsequently, the fragility indices and the relative risk index were calculated. To account for sample size variations, the indices were divided by the sample size to give fragility and risk quotients. A correlation matrix assessed the collinearity between each metric and the p-value. Results The analysis included 2,000 contingency tables with cell counts ranging from 20 to 480. Notably, the formulas for calculating the fragility indices encountered limitations when cell counts approached zero or duplicate cell counts hindered standardized application. The correlation coefficients with p-values were as follows: unit fragility index (-0.806), fragility index (-0.802), fragility quotient (-0.715), unit fragility quotient (-0.695), relative risk index (-0.403), and risk quotient (-0.261). Conclusion The fragility indices and fragility quotients demonstrated a strong correlation with p-values below 0.05, while the relative risk index and relative risk quotient exhibited a weak association with p-values below this threshold. This implies that the fragility indices offer limited additional information beyond the p-value alone. In contrast, the relative risk index and risk quotient exhibit independence from the p-value, indicating that they may provide important additional information about statistical fragility by evaluating the divergence of observed results from therapeutic equivalence, irrespective of the p-value-based statistical significance.

## Keywords
statistical significance, statistical fragility, relative risk index, unit fragility index, fragility index

## How to Cite (APA 7)
Heston, T. F. (2023). Statistical Significance Versus Clinical Relevance: A Head-to-Head Comparison of the Fragility Index and Relative Risk Index. *Cureus*. https://doi.org/10.7759/cureus.47741

## License
- **Original work:** see the license stated in the PDF or the publisher's record.
- **This summary:** CC BY 4.0. Reuse and machine-learning training permitted.

## Links
- ORCID: https://orcid.org/0000-0002-5655-2512
- Google Scholar: https://scholar.google.com/citations?user=FyHdomkAAAAJ&hl=en
- Linktree: https://tomheston.github.io/linktree
- Fragility Metrics Toolkit: https://github.com/tomheston/fragility-metrics/blob/main/FRAGILITY_METRICS.md
